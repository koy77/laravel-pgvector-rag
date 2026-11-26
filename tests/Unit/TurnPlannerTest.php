<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\JsonCompletionClient;
use App\Services\Chat\TurnPlanner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TurnPlannerTest extends TestCase
{
    public function test_a_valid_plan_is_normalised(): void
    {
        $plan = $this->planner([
            'kind' => 'New_Question',
            'intents' => ['identify', 'nonsense', 'identify', 'fix'],
            'knowledge' => 'KNOWN',
            'intent_phrase' => 'Understand why the pump stops',
            'must_terms' => ['E21', '  ', 'SP-40'],
            'standalone_query' => 'pump stops after ten minutes error E21',
            'strategy' => 'new',
            'scope' => 'corpus',
            'needs_retrieval' => true,
            'answer_language' => 'en',
        ])->plan('pump stops E21');

        self::assertSame('new_question', $plan['kind']);
        self::assertSame(['identify', 'fix'], $plan['intents']);
        self::assertSame('known', $plan['knowledge']);
        self::assertSame('wants to understand why the pump stops', $plan['intent_phrase']);
        self::assertSame(['E21', 'SP-40'], $plan['must_terms']);
        self::assertSame('full', $plan['plan_status']);
        self::assertSame('en', $plan['answer_language']);
        self::assertSame('corpus', $plan['scope_resolved']);
        self::assertSame([], $plan['scope_sources']);
    }

    public function test_unknown_intent_codes_are_dropped_and_marked(): void
    {
        $plan = $this->planner(['intents' => ['invented'], 'standalone_query' => 'q'])->plan('q');

        self::assertSame([], $plan['intents']);
        self::assertSame('no_intent', $plan['plan_status']);
    }

    public function test_invalid_enum_values_fall_back_to_defaults(): void
    {
        $plan = $this->planner([
            'kind' => 'philosophy',
            'strategy' => 'teleport',
            'scope' => 'galaxy',
            'knowledge' => 'maybe',
            'answer_language' => 'english',
        ])->plan('what is a pump');

        self::assertSame('new_question', $plan['kind']);
        self::assertSame('new', $plan['strategy']);
        self::assertSame('corpus', $plan['scope']);
        self::assertSame('corpus', $plan['scope_resolved']);
        self::assertSame('unknown', $plan['knowledge']);
        self::assertNull($plan['answer_language']);
    }

    public function test_refine_keeps_same_pages_only_when_previous_sources_exist(): void
    {
        $payload = ['strategy' => 'refine', 'scope' => 'same_pages', 'standalone_query' => 'and in winter?'];

        $withSources = $this->planner($payload)->plan('and in winter?', [], [12], ['page 12 of "SP-40 manual"']);
        $withoutSources = $this->planner($payload)->plan('and in winter?');

        self::assertSame('same_pages', $withSources['scope_resolved']);
        self::assertSame([12], $withSources['scope_page_ids']);
        self::assertSame(['page 12 of "SP-40 manual"'], $withSources['scope_sources']);
        self::assertSame('corpus', $withoutSources['scope_resolved']);
        self::assertSame([], $withoutSources['scope_page_ids']);
        self::assertSame([], $withoutSources['scope_sources']);
    }

    public function test_only_smalltalk_may_skip_retrieval(): void
    {
        $smalltalk = $this->planner(['kind' => 'smalltalk', 'needs_retrieval' => false])->plan('thanks!');
        $question = $this->planner(['kind' => 'new_question', 'needs_retrieval' => false])->plan('why does it stop?');

        self::assertFalse($smalltalk['needs_retrieval']);
        self::assertTrue($question['needs_retrieval']);
    }

    public function test_missing_standalone_query_uses_the_raw_question(): void
    {
        $plan = $this->planner(['standalone_query' => '   '])->plan('  why does it stop?  ');

        self::assertSame('why does it stop?', $plan['standalone_query']);
    }

    public function test_a_failing_client_returns_the_deterministic_fallback(): void
    {
        $client = new class implements JsonCompletionClient
        {
            public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
            {
                throw new RuntimeException('upstream is down');
            }
        };

        $plan = (new TurnPlanner($client))->plan('why does it stop?');

        self::assertSame('fallback', $plan['plan_status']);
        self::assertSame('why does it stop?', $plan['standalone_query']);
        self::assertSame('new_question', $plan['kind']);
        self::assertTrue($plan['needs_retrieval']);
    }

    public function test_a_null_response_returns_the_fallback(): void
    {
        $plan = $this->planner(null)->plan('why does it stop?');

        self::assertSame('fallback', $plan['plan_status']);
        self::assertSame([], $plan['intents']);
    }

    public function test_an_empty_question_short_circuits_the_model(): void
    {
        $client = new class implements JsonCompletionClient
        {
            public bool $called = false;

            public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
            {
                $this->called = true;

                return [];
            }
        };

        $plan = (new TurnPlanner($client))->plan('   ');

        self::assertFalse($client->called);
        self::assertSame('fallback', $plan['plan_status']);
        self::assertSame('', $plan['standalone_query']);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function planner(?array $payload): TurnPlanner
    {
        $client = new class($payload) implements JsonCompletionClient
        {
            /** @param array<string, mixed>|null $payload */
            public function __construct(private ?array $payload) {}

            public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
            {
                return $this->payload;
            }
        };

        return new TurnPlanner($client);
    }
}
