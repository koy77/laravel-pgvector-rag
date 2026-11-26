<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\EmbeddingProvider;
use App\Jobs\IndexPageCard;
use App\Models\Document;
use App\Models\PageCard;
use App\Services\Search\HybridSearchService;
use App\Services\Search\SearchQuery;
use Database\Seeders\KbDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The retrieval path against real PostgreSQL: SQL, pgvector operators, the
 * generated tsvector column and the fusion all run for real. Skipped when the
 * connection is not PostgreSQL, because none of it exists on SQLite.
 */
final class HybridSearchTest extends TestCase
{
    use RefreshDatabase;

    private HybridSearchService $search;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'pgsql') {
            self::markTestSkipped('Hybrid retrieval requires PostgreSQL with pgvector.');
        }

        $this->seed(KbDemoSeeder::class);

        PageCard::query()->pluck('id')->each(fn (int $id) => IndexPageCard::dispatchSync($id));

        $this->search = $this->app->make(HybridSearchService::class);
    }

    public function test_an_exact_code_is_found_by_full_text_and_ranks_first(): void
    {
        $results = $this->search->search(new SearchQuery(
            vector: $this->queryVector('controller error E21'),
            text: 'controller error E21',
            plan: ['intents' => [], 'knowledge' => 'known'],
        ));

        self::assertNotEmpty($results);
        self::assertStringContainsString('C-24 Controller', $results->first()->documentName);
        self::assertContains('fts', $results->first()->origins);
    }

    public function test_a_paraphrase_reaches_the_corpus_through_a_vector_channel(): void
    {
        $results = $this->search->search(new SearchQuery(
            vector: $this->queryVector('motor shuts down when it is very hot'),
            text: 'motor shuts down when it is very hot',
            plan: ['intents' => [], 'knowledge' => 'unknown'],
        ));

        $documents = $results->take(3)->pluck('documentName')->implode(' | ');

        self::assertStringContainsString('FSB-07', $documents);
    }

    public function test_scope_restricts_retrieval_to_the_given_pages(): void
    {
        $scope = DB::table('document_pages as p')
            ->join('documents as d', 'd.id', '=', 'p.document_id')
            ->where('d.name', 'like', 'C-24%')
            ->where('p.page', 9)
            ->value('p.id');

        $results = $this->search->search(new SearchQuery(
            vector: $this->queryVector('pressure switch start pressure'),
            text: 'pressure switch start pressure',
            plan: ['intents' => [], 'knowledge' => 'known'],
            scopePageIds: [(int) $scope],
        ));

        self::assertNotEmpty($results);

        foreach ($results as $row) {
            self::assertSame((int) $scope, $row->documentPageId);
        }
    }

    public function test_disabled_cards_never_enter_the_result_set(): void
    {
        $card = PageCard::query()
            ->whereHas('page.document', fn ($query) => $query->where('name', 'like', 'C-24%'))
            ->where('question', 'like', '%E21%')
            ->firstOrFail();

        $card->update(['review_status' => PageCard::REVIEW_STATUS_DISABLED]);

        $results = $this->search->search(new SearchQuery(
            vector: $this->queryVector('controller error E21'),
            text: 'controller error E21',
            plan: ['intents' => [], 'knowledge' => 'known'],
        ));

        self::assertNotContains($card->id, $results->pluck('pageCardId')->all());
    }

    public function test_a_local_document_gets_the_geo_boost(): void
    {
        $results = $this->search->search(new SearchQuery(
            vector: $this->queryVector('dry running check pump'),
            text: 'dry running check pump',
            plan: ['intents' => [], 'knowledge' => 'unknown'],
            userCountryId: 2,
        ));

        $geoed = $results->first(fn (object $row) => in_array('geo_country', $row->origins, true));

        self::assertNotNull($geoed);
        self::assertSame(2, Document::query()->findOrFail($geoed->documentId)->country_id);
    }

    public function test_reindexing_a_card_is_idempotent(): void
    {
        $card = PageCard::query()->firstOrFail();
        $expected = 2 + 2 * count($card->intentCodes());

        IndexPageCard::dispatchSync($card->id);
        IndexPageCard::dispatchSync($card->id);

        self::assertSame($expected, DB::table('page_card_vectors')->where('page_card_id', $card->id)->count());
        self::assertSame(1, DB::table('page_card_vectors')->where('page_card_id', $card->id)->where('ref_key', 'question')->count());
    }

    /**
     * @return array<int, float>
     */
    private function queryVector(string $text): array
    {
        return (array) ($this->app->make(EmbeddingProvider::class)->embed($text, EmbeddingProvider::TASK_QUERY)['vector'] ?? []);
    }
}
