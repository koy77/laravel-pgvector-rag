<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Contracts\JsonCompletionClient;
use App\Support\KbIntents;

/**
 * The planner, without a model: a canned JSON reply per demo question.
 *
 * It exists so `php artisan kb:demo` can exercise the real TurnPlanner —
 * prompt building, normalisation, intent validation, scope resolution — with no
 * API key. Pass --llm to the command to swap this for OpenAiJsonCompletionClient.
 */
class ScriptedJsonCompletionClient implements JsonCompletionClient
{
    /** @var array<string, array<string, mixed>> */
    private array $plans;

    public function __construct()
    {
        $this->plans = [
            'The pump stops after about ten minutes and the display shows E21. What does that mean?' => [
                'kind' => 'new_question',
                'intents' => [KbIntents::IDENTIFY],
                'knowledge' => 'known',
                'intent_phrase' => 'wants to understand what error E21 means on the controller',
                'must_terms' => ['E21'],
                'standalone_query' => 'controller error E21 pump stops after ten minutes',
                'strategy' => 'new',
                'scope' => 'corpus',
                'needs_retrieval' => true,
                'answer_language' => 'en',
            ],
            'How do I set the start pressure on the pressure switch?' => [
                'kind' => 'new_question',
                'intents' => [KbIntents::CONFIGURE],
                'knowledge' => 'known',
                'intent_phrase' => 'wants to set the start pressure on the pressure switch',
                'must_terms' => ['pressure switch'],
                'standalone_query' => 'set start pressure pressure switch procedure',
                'strategy' => 'new',
                'scope' => 'corpus',
                'needs_retrieval' => true,
                'answer_language' => 'en',
            ],
            'Why does the motor cut out when the sun gets strong?' => [
                'kind' => 'new_question',
                'intents' => [KbIntents::IDENTIFY],
                'knowledge' => 'unknown',
                'intent_phrase' => 'wants to understand why the motor shuts down when it gets hot',
                'must_terms' => [],
                'standalone_query' => 'motor shuts down on hot afternoon overheating',
                'strategy' => 'new',
                'scope' => 'corpus',
                'needs_retrieval' => true,
                'answer_language' => 'en',
            ],
            'Which controller should I use with a 48 V array?' => [
                'kind' => 'new_question',
                'intents' => [KbIntents::CHOOSE, KbIntents::CONFIGURE],
                'knowledge' => 'known',
                'intent_phrase' => 'wants to choose a controller for a 48 V array',
                'must_terms' => ['48 V', 'C-24'],
                'standalone_query' => 'controller compatibility 48 V array',
                'strategy' => 'new',
                'scope' => 'corpus',
                'needs_retrieval' => true,
                'answer_language' => 'en',
            ],
            'And for a shallow well?' => [
                'kind' => 'follow_up',
                'intents' => [KbIntents::CHOOSE],
                'knowledge' => 'unknown',
                'intent_phrase' => 'wants to choose equipment for a shallow well',
                'must_terms' => [],
                'standalone_query' => 'which pump suits a shallow well',
                'strategy' => 'refine',
                'scope' => 'same_pages',
                'needs_retrieval' => true,
                'answer_language' => 'en',
            ],
        ];
    }

    public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
    {
        // The prompt carries the whole conversation; only the latest message may
        // select a scripted plan, otherwise an earlier question in the history
        // wins the match.
        $latest = $userPrompt;

        if (preg_match('/Latest user message:\s*(.+?)\s*Recent conversation:/s', $userPrompt, $matches) === 1) {
            $latest = $matches[1];
        }

        foreach ($this->plans as $question => $plan) {
            if (str_contains($latest, $question)) {
                return $plan;
            }
        }

        return [
            'kind' => 'new_question',
            'intents' => [],
            'knowledge' => 'unknown',
            'intent_phrase' => '',
            'must_terms' => [],
            'standalone_query' => '',
            'strategy' => 'new',
            'scope' => 'corpus',
            'needs_retrieval' => true,
            'answer_language' => 'en',
        ];
    }
}
