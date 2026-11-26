<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\EmbeddingProvider;
use App\Models\PageCard;
use App\Support\KbIntents;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * One card, all of its vectors.
 *
 * Indexing runs on a queue because it is a network call per text: a page card
 * costs one request for the question, one for the summary and two per declared
 * intent. The job is idempotent — vectors are upserted on
 * (page_card_id, ref_key, model) — so a retried or replayed job converges on the
 * same rows instead of duplicating them.
 */
class IndexPageCard implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 120;

    public function __construct(public int $pageCardId) {}

    public function handle(EmbeddingProvider $provider): void
    {
        $card = PageCard::query()->find($this->pageCardId);

        if ($card === null) {
            return;
        }

        $texts = [
            ['kind' => 'question', 'ref_key' => 'question', 'text' => (string) $card->question],
            ['kind' => 'summary', 'ref_key' => 'summary', 'text' => (string) $card->summary],
        ];

        foreach ($card->intentCodes() as $code) {
            $intent = KbIntents::ALL[$code] ?? null;

            if ($intent === null) {
                continue;
            }

            // Both knowledge variants are indexed: the query planner tells which
            // one the user's phrasing matches, retrieval then weights accordingly.
            $texts[] = ['kind' => 'intent', 'ref_key' => "intent:{$code}:unknown", 'text' => $intent['unknown']];
            $texts[] = ['kind' => 'intent', 'ref_key' => "intent:{$code}:known", 'text' => $intent['known']];
        }

        $result = $provider->embedMany(array_column($texts, 'text'));

        foreach ($texts as $index => $row) {
            $vector = $result['vectors'][$index] ?? [];

            if ($vector === []) {
                continue;
            }

            $this->store($card->id, $row['kind'], $row['ref_key'], $result['model'], $vector);
        }

        // Vectors from an older model are dropped: mixing two embedding spaces in
        // one query produces distances that mean nothing.
        DB::table('page_card_vectors')
            ->where('page_card_id', $card->id)
            ->where('model', '!=', $result['model'])
            ->delete();
    }

    /**
     * @param  array<int, float>  $vector
     */
    private function store(int $pageCardId, string $kind, string $refKey, string $model, array $vector): void
    {
        $literal = '['.implode(',', array_map(fn ($value) => (float) $value, $vector)).']';

        DB::statement(
            'INSERT INTO page_card_vectors (page_card_id, kind, ref_key, model, embedding, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?::vector, now(), now())
             ON CONFLICT (page_card_id, ref_key, model)
             DO UPDATE SET embedding = EXCLUDED.embedding, updated_at = now()',
            [$pageCardId, $kind, $refKey, $model, $literal],
        );
    }
}
