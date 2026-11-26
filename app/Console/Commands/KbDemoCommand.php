<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\EmbeddingProvider;
use App\Contracts\JsonCompletionClient;
use App\Jobs\IndexPageCard;
use App\Models\PageCard;
use App\Services\Chat\TurnPlanner;
use App\Services\Llm\OpenAiJsonCompletionClient;
use App\Services\Search\HybridSearchService;
use App\Services\Search\SearchQuery;
use App\Support\Demo\ScriptedJsonCompletionClient;
use Database\Seeders\KbDemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;

/**
 * Runs the full retrieval path end to end against the demo corpus: plan the
 * question, embed it, search four channels, fuse, print every step.
 *
 * By default the LLM is replaced by a scripted client (see
 * ScriptedJsonCompletionClient) so the command works with no API key; pass --llm
 * to send the same questions through OpenAI.
 */
class KbDemoCommand extends Command
{
    protected $signature = 'kb:demo {--llm : Use OpenAI for the turn planner and embeddings} {--fresh : Re-seed and re-index before running}';

    protected $description = 'Show the planner, the four retrieval channels and the fused ranking on the demo corpus.';

    /** @var array<int, string> */
    private const QUESTIONS = [
        'The pump stops after about ten minutes and the display shows E21. What does that mean?',
        'How do I set the start pressure on the pressure switch?',
        'Why does the motor cut out when the sun gets strong?',
        'Which controller should I use with a 48 V array?',
        'And for a shallow well?',
    ];

    public function handle(EmbeddingProvider $embeddings, HybridSearchService $search): int
    {
        $this->ensureCorpus();
        $indexed = $this->indexCorpus();

        $this->line(sprintf(
            '<info>%d page cards indexed with %s (%d dims)</info>',
            $indexed,
            $embeddings->model(),
            $embeddings->dimensions(),
        ));

        $planner = new TurnPlanner(
            $this->plannerClient(),
            (string) config('kb.planner.model', 'gpt-4o-mini'),
            $this->laravel->make(LoggerInterface::class),
        );

        /** @var array<int, array{user: string, assistant: string}> $history */
        $history = [];
        /** @var array<int, int> $previousPageIds */
        $previousPageIds = [];
        /** @var array<int, string> $previousSourceLabels */
        $previousSourceLabels = [];

        foreach (self::QUESTIONS as $question) {
            $plan = $planner->plan($question, $history, $previousPageIds, $previousSourceLabels);
            $queryVector = $this->vector($embeddings, $plan['standalone_query']);
            $intentVector = $plan['intent_phrase'] !== null ? $this->vector($embeddings, $plan['intent_phrase']) : null;

            $searchQuery = new SearchQuery(
                vector: $queryVector,
                text: $plan['standalone_query'],
                plan: $plan,
                intentVector: $intentVector,
                scopePageIds: $plan['scope_page_ids'] ?? [],
            );

            $channels = $search->channels($searchQuery);
            $results = $search->search($searchQuery);

            $this->newLine();
            $this->line('<comment>Q: '.$question.'</comment>');
            $this->line(sprintf(
                'plan: kind=%s intents=[%s] knowledge=%s strategy=%s scope=%s%s',
                $plan['kind'],
                implode(',', $plan['intents']) ?: '-',
                $plan['knowledge'],
                $plan['strategy'],
                $plan['scope_resolved'],
                $plan['must_terms'] === [] ? '' : ' must_terms=['.implode(',', $plan['must_terms']).']',
            ));
            $this->line('query: '.$plan['standalone_query']);
            $this->line('intent phrase: '.($plan['intent_phrase'] ?? '—'));

            if (($plan['scope_sources'] ?? []) !== []) {
                $this->line('scope: '.implode(', ', $plan['scope_sources']));
            }

            foreach (['question' => 'question vector', 'summary' => 'summary vector', 'intent' => 'intent vector', 'fts' => 'full text'] as $key => $label) {
                $this->channelTable($label, $channels[$key]);
            }

            $this->table(
                ['#', 'page card', 'document', 'p.', 'sim', 'score', 'channels'],
                $results->take(5)->values()->map(fn ($row, $index) => [
                    $index + 1,
                    $row->pageCardId,
                    mb_strimwidth($row->documentName, 0, 38, '…'),
                    $row->page,
                    number_format($row->similarity, 3),
                    number_format($row->score, 5),
                    implode(', ', $row->origins),
                ])->all(),
            );

            $history[] = ['user' => $question, 'assistant' => '(answer generation is out of scope for this demo)'];
            $previousPageIds = $results->pluck('documentPageId')->map(fn ($id) => (int) $id)->all();
            $previousSourceLabels = $results->take(3)->map(
                fn ($row) => 'page '.$row->page.' of "'.$row->documentName.'"',
            )->all();
        }

        $this->newLine();
        $this->line('<info>How to read this:</info> a card in several channels outranks a card that only one channel found;');
        $this->line('exact codes such as E21 usually arrive through full text, paraphrases through the question vector.');
        $this->line('Every number comes from config/kb.php — weights, k, the similarity gate and the boosts.');

        return self::SUCCESS;
    }

    private function ensureCorpus(): void
    {
        if (PageCard::query()->exists() && ! $this->option('fresh')) {
            return;
        }

        $this->call('db:seed', ['--class' => KbDemoSeeder::class, '--force' => true]);
    }

    private function indexCorpus(): int
    {
        $ids = PageCard::query()->pluck('id');

        foreach ($ids as $id) {
            IndexPageCard::dispatchSync($id);
        }

        return $ids->count();
    }

    /**
     * @return array<int, float>
     */
    private function vector(EmbeddingProvider $embeddings, string $text): array
    {
        return (array) ($embeddings->embed($text, EmbeddingProvider::TASK_QUERY)['vector'] ?? []);
    }

    private function plannerClient(): JsonCompletionClient
    {
        if ($this->option('llm')) {
            return new OpenAiJsonCompletionClient;
        }

        return new ScriptedJsonCompletionClient;
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     */
    private function channelTable(string $label, Collection $rows): void
    {
        if ($rows->isEmpty()) {
            $this->line("  {$label}: no hits");

            return;
        }

        $this->line("  {$label}");

        $this->table(
            ['#', 'page card', 'page', 'value'],
            $rows->take(3)->values()->map(fn ($row, $index) => [
                $index + 1,
                $row->page_card_id,
                $row->page,
                number_format((float) ($row->similarity ?? $row->rank ?? 0), 3),
            ])->all(),
        );
    }
}
