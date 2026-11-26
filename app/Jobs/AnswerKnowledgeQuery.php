<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\EmbeddingProvider;
use App\Services\Chat\TurnPlanner;
use App\Services\Search\HybridSearchService;
use App\Services\Search\SearchHit;
use App\Services\Search\SearchQuery;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Collection;

/**
 * One question, one scenario: plan → embed → hybrid search.
 *
 * This is the sync path (no ShouldQueue), so the controller can call
 * dispatch_sync() and receive the result. The job owns the sequence; each step
 * stays in its own stateless service and remains reusable on its own.
 */
final class AnswerKnowledgeQuery
{
    use Dispatchable;

    /**
     * @param  array<int, array{user: string, assistant: string}>  $history
     * @param  array<int, int>  $previousPageIds
     * @param  array<int, string>  $previousSourceLabels
     */
    public function __construct(
        private readonly string $question,
        private readonly array $history = [],
        private readonly array $previousPageIds = [],
        private readonly array $previousSourceLabels = [],
        private readonly ?int $countryId = null,
    ) {}

    /**
     * @return array{plan: array<string, mixed>, results: Collection<int, SearchHit>}
     */
    public function handle(
        TurnPlanner $planner,
        EmbeddingProvider $embeddings,
        HybridSearchService $search,
    ): array {
        $plan = $planner->plan($this->question, $this->history, $this->previousPageIds, $this->previousSourceLabels);

        $queryVector = (array) ($embeddings->embed($plan['standalone_query'], EmbeddingProvider::TASK_QUERY)['vector'] ?? []);
        $intentVector = $plan['intent_phrase'] !== null
            ? (array) ($embeddings->embed($plan['intent_phrase'], EmbeddingProvider::TASK_QUERY)['vector'] ?? [])
            : null;

        $results = $search->search(new SearchQuery(
            vector: $queryVector,
            text: $plan['standalone_query'],
            plan: $plan,
            intentVector: $intentVector,
            scopePageIds: $plan['scope_page_ids'] ?? [],
            userCountryId: $this->countryId,
        ));

        return ['plan' => $plan, 'results' => $results];
    }
}
