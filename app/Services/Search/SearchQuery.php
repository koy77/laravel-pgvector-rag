<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * Everything one retrieval run needs, as one value object.
 *
 * The search method used to take eight positional arguments, which made every
 * call site a guessing game and every new option a breaking change. The plan is
 * kept as the planner's array because it is model output with a documented
 * shape; the typed accessors below are the only parts of it this class depends
 * on, which keeps the coupling to the planner explicit.
 */
final readonly class SearchQuery
{
    /**
     * @param  array<int, float>  $vector
     * @param  array<string, mixed>  $plan  the turn planner's normalised output
     * @param  array<int, float>|null  $intentVector
     * @param  array<int, int>  $scopePageIds
     * @param  array<int, int>  $userRegionIds
     */
    public function __construct(
        public array $vector,
        public ?string $text = null,
        public array $plan = [],
        public ?string $lang = null,
        public ?array $intentVector = null,
        public array $scopePageIds = [],
        public ?int $userCountryId = null,
        public array $userRegionIds = [],
    ) {}

    /** @return array<int, string> */
    public function intents(): array
    {
        return array_values(array_filter((array) ($this->plan['intents'] ?? []), 'is_string'));
    }

    /** @return array<int, string> */
    public function mustTerms(): array
    {
        return array_values(array_filter((array) ($this->plan['must_terms'] ?? []), 'is_string'));
    }

    public function knowledge(): string
    {
        $knowledge = (string) ($this->plan['knowledge'] ?? 'unknown');

        return in_array($knowledge, ['known', 'unknown'], true) ? $knowledge : 'unknown';
    }
}
