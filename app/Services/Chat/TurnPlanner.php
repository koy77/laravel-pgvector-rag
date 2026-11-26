<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Contracts\JsonCompletionClient;
use App\Support\KbIntents;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The first LLM call of a turn.
 *
 * It never retrieves and never answers: it reads the user's message and returns
 * the hidden meaning (kind + intent phrase), the exact terms the message names,
 * a standalone search query, and how the previous turn should be treated
 * (strategy + retrieval scope).
 *
 * Everything the planner returns is untrusted model output, so it is normalised
 * against a fixed vocabulary here: an unknown intent is dropped, an unknown
 * strategy becomes "new", a refinement without previous pages falls back to the
 * whole corpus. Retrieval therefore never depends on the model behaving.
 */
class TurnPlanner
{
    private const KINDS = ['new_question', 'follow_up', 'clarification', 'smalltalk'];

    private const STRATEGIES = ['new', 'refine', 'switch'];

    private const SCOPES = ['same_pages', 'corpus'];

    private const PROMPT_VERSION = 'turn-planner-v1';

    private LoggerInterface $logger;

    public function __construct(
        private JsonCompletionClient $client,
        private string $model = 'gpt-4o-mini',
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger;
    }

    /**
     * @param  array<int, array{user: string, assistant: string}>  $history  last answered turns, oldest first
     * @param  array<int, int>  $previousPageIds  pages the previous answer used (enables same_pages scope)
     * @param  array<int, string>  $previousSourceLabels  human labels of those pages, for the prompt
     * @return array<string, mixed>
     */
    public function plan(
        string $question,
        array $history = [],
        array $previousPageIds = [],
        array $previousSourceLabels = [],
    ): array {
        $question = trim($question);
        $fallback = $this->fallback($question);

        if ($question === '') {
            return $fallback;
        }

        $startedAt = microtime(true);

        try {
            $result = $this->client->complete(
                $this->systemPrompt(),
                $this->userPrompt($question, $history, $previousSourceLabels),
                $this->model,
                0.0,
                ['purpose' => 'turn_planning', 'prompt_version' => self::PROMPT_VERSION],
            );
        } catch (Throwable $e) {
            $this->logger->warning('Turn planning failed; falling back to the raw question.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return $fallback;
        }

        if (! is_array($result)) {
            $this->logger->warning('Turn planner returned no JSON; falling back to the raw question.');

            return $fallback;
        }

        $plan = $this->normalize($result, $question, $previousPageIds, $previousSourceLabels);

        $this->logger->info('turn_plan', [
            'kind' => $plan['kind'],
            'intents' => $plan['intents'],
            'strategy' => $plan['strategy'],
            'scope_resolved' => $plan['scope_resolved'],
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        ]);

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, int>  $previousPageIds
     * @param  array<int, string>  $previousSourceLabels
     * @return array<string, mixed>
     */
    private function normalize(array $result, string $question, array $previousPageIds, array $previousSourceLabels): array
    {
        $kind = strtolower(trim((string) ($result['kind'] ?? '')));

        if (! in_array($kind, self::KINDS, true)) {
            $kind = 'new_question';
        }

        $intents = [];

        foreach ((array) ($result['intents'] ?? $result['intent'] ?? []) as $code) {
            $code = is_string($code) ? trim($code) : '';

            if (KbIntents::isValid($code) && ! in_array($code, $intents, true)) {
                $intents[] = $code;
            }
        }

        $knowledge = strtolower(trim((string) ($result['knowledge'] ?? '')));

        if (! in_array($knowledge, ['unknown', 'known'], true)) {
            $knowledge = 'unknown';
        }

        $phrase = trim((string) ($result['intent_phrase'] ?? ''));

        if ($phrase !== '' && ! str_starts_with(mb_strtolower($phrase), 'wants to')) {
            $phrase = 'wants to '.mb_lcfirst(mb_substr($phrase, 0, 200));
        }

        $mustTerms = [];

        foreach ((array) ($result['must_terms'] ?? []) as $term) {
            if (is_string($term) && trim($term) !== '') {
                $mustTerms[] = mb_substr(trim($term), 0, 120);
            }
        }

        $standalone = trim((string) ($result['standalone_query'] ?? ''));

        if ($standalone === '') {
            $standalone = $question;
        }

        $strategy = strtolower(trim((string) ($result['strategy'] ?? '')));

        if (! in_array($strategy, self::STRATEGIES, true)) {
            $strategy = 'new';
        }

        $scope = strtolower(trim((string) ($result['scope'] ?? '')));

        if (! in_array($scope, self::SCOPES, true)) {
            $scope = 'corpus';
        }

        $scopeResolved = $scope;

        if ($strategy !== 'refine' || ($scope === 'same_pages' && $previousPageIds === [])) {
            $scopeResolved = 'corpus';
        }

        $language = trim((string) ($result['answer_language'] ?? ''));

        if (! preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/', $language)) {
            $language = null;
        }

        $needsRetrieval = array_key_exists('needs_retrieval', $result)
            ? filter_var($result['needs_retrieval'], FILTER_VALIDATE_BOOLEAN)
            : true;

        // Only smalltalk may skip retrieval: every knowledge question is searched.
        if ($kind !== 'smalltalk') {
            $needsRetrieval = true;
        }

        return [
            'kind' => $kind,
            'intents' => array_slice($intents, 0, 2),
            'knowledge' => $knowledge,
            'intent_phrase' => $phrase !== '' ? mb_substr($phrase, 0, 200) : null,
            'must_terms' => array_slice(array_values(array_unique($mustTerms)), 0, 10),
            'standalone_query' => mb_substr($standalone, 0, 2000),
            'strategy' => $strategy,
            'scope' => $scope,
            'scope_resolved' => $scopeResolved,
            'scope_page_ids' => $scopeResolved === 'same_pages' ? array_values($previousPageIds) : [],
            'scope_sources' => $scopeResolved === 'same_pages' ? array_values($previousSourceLabels) : [],
            'plan_status' => $intents === [] ? 'no_intent' : 'full',
            'needs_retrieval' => $needsRetrieval,
            'answer_language' => $language,
        ];
    }

    /** @return array<string, mixed> */
    private function fallback(string $question): array
    {
        return [
            'kind' => 'new_question',
            'intents' => [],
            'knowledge' => 'unknown',
            'intent_phrase' => null,
            'must_terms' => [],
            'standalone_query' => $question,
            'strategy' => 'new',
            'scope' => 'corpus',
            'scope_resolved' => 'corpus',
            'scope_page_ids' => [],
            'scope_sources' => [],
            'plan_status' => 'fallback',
            'needs_retrieval' => true,
            'answer_language' => null,
        ];
    }

    /**
     * @param  array<int, array{user: string, assistant: string}>  $history
     * @param  array<int, string>  $previousSourceLabels
     */
    private function userPrompt(string $question, array $history, array $previousSourceLabels): string
    {
        $history = array_slice($history, -4);

        $historyText = $history === []
            ? 'No previous turns.'
            : implode("\n\n", array_map(
                fn (array $turn) => 'User: '.$turn['user']."\nAssistant: ".$turn['assistant'],
                $history,
            ));

        $sourcesText = $previousSourceLabels === []
            ? 'No previous sources.'
            : implode("\n", array_map(fn (string $label) => '- '.$label, $previousSourceLabels));

        return "Latest user message:\n{$question}\n\n"
            ."Recent conversation:\n{$historyText}\n\n"
            ."Sources the previous answer used:\n{$sourcesText}\n\n"
            .'Return the JSON plan only.';
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
You are the query planner for a technical support assistant. You never answer the user and you never search. Return one JSON object only, with no prose and no markdown fences.

Your job: read the latest message and state the hidden meaning behind it — what the person actually wants to find out or do.

Classify the message:
- new_question — a different question or a new topic;
- follow_up — depends on the previous turn (pronouns such as it, this, that, they, "what about", "and", or an omitted subject);
- clarification — asks to explain, shorten, or expand the previous answer;
- smalltalk — greeting, thanks, or anything that needs no knowledge lookup.

PROMPT
            .KbIntents::promptBlock()."\n\n"
            .KbIntents::plannerRules()."\n\n"
            .<<<'PROMPT'
Strategy rules (how to treat the previous turn):
- new      — a different question or topic; scope is corpus;
- refine   — a refinement inside the same topic ("and above 40 degrees?", "tell me more", "what about the 48 V model?"); choose the narrowest scope that still has a chance to answer;
- switch   — the user changed topic inside the same conversation; scope is corpus.

There is no "clarify" strategy: search always runs. When the message is vague or incomplete, choose new (or refine when it continues the previous topic), write the best standalone_query you can, and let retrieval decide. Set needs_retrieval to false only for smalltalk that needs no knowledge lookup.

Scope rules (only for refine):
- same_pages — the answer is very likely on the pages the previous answer used;
- corpus     — anywhere.

Return exactly:
{
  "kind": "new_question|follow_up|clarification|smalltalk",
  "intents": ["identify"],
  "knowledge": "unknown|known",
  "intent_phrase": "wants to understand why the pump stops after ten minutes",
  "must_terms": ["E21"],
  "standalone_query": "self-contained search question",
  "strategy": "new|refine|switch",
  "scope": "same_pages|corpus",
  "needs_retrieval": true,
  "answer_language": "en"
}

Rules for intents:
- One code, or two only when the message genuinely carries two goals. Put the dominant one first.
- Never invent a code that is not in the allowed list.

Rules for must_terms:
- Exact strings the user named: model numbers, error codes, part names, units. Empty when nothing exact was named.
- Copy them as written; do not translate or normalise.

Rules for standalone_query:
- Self-contained question for database search. Resolve pronouns and omitted subjects from the recent conversation.
- Keep names, numbers, units and language exactly. Do not add facts that are not in the message or history.

answer_language is the language of the latest message as a short code (for example en, de, uk).
PROMPT;
    }
}
