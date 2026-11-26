<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Models\PageCard;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Hybrid retrieval over page cards.
 *
 * Four channels run against one corpus and their ranked lists are fused:
 *
 *   question — cosine similarity of the query against the card's question vector
 *   summary  — the same query against the card's summary vector (tie breaker)
 *   intent   — the query's intent phrase against the card's intent phrases, with
 *              the variant matching the query's knowledge state weighted higher
 *   fts      — PostgreSQL full text over question + summary + body
 *
 * The question channel answers "does this page talk about the same thing", the
 * text channel answers "does this page contain the exact term the user typed"
 * (a model number, an error code), and the intent channel answers "is this the
 * kind of thing the user is trying to do". Each channel is weak alone; the
 * fusion is what makes the result stable.
 */
class HybridSearchService
{
    public function __construct(private ReciprocalRankFusion $fusion) {}

    /**
     * @return Collection<int, SearchHit>
     */
    public function search(SearchQuery $query): Collection
    {
        $limit = (int) config('kb.search.limit', 20);
        $minSimilarity = (float) config('kb.search.min_similarity', 0.35);

        $channels = $this->channels($query);

        $question = $channels['question'];
        $summary = $channels['summary'];
        $intent = $channels['intent'];
        $text = $channels['fts'];

        if ($question->isEmpty() && $summary->isEmpty() && $intent->isEmpty() && $text->isEmpty()) {
            return collect();
        }

        $fused = $this->fusion->fuse(
            [
                'question' => $question->pluck('page_card_id')->all(),
                'summary' => $summary->pluck('page_card_id')->all(),
                'intent' => $intent->pluck('page_card_id')->all(),
                'fts' => $text->pluck('page_card_id')->all(),
            ],
            (array) config('kb.rrf.weights', []),
            (int) config('kb.rrf.k', 60),
        );

        $meta = $question->merge($summary)->merge($intent)->merge($text)->keyBy('page_card_id');
        $vectors = $question->merge($summary)->merge($intent)->keyBy('page_card_id');
        $textFloor = (float) config('kb.search.text_similarity', 0.5);

        /** @var array<int, SearchHit> $hits */
        $hits = [];

        foreach ($fused as $pageCardId => $fusedRow) {
            $pageCardId = (int) $pageCardId;
            $row = $meta->get($pageCardId);

            if ($row === null) {
                continue;
            }

            $hits[$pageCardId] = new SearchHit(
                pageCardId: (int) $pageCardId,
                documentPageId: (int) $row->document_page_id,
                documentId: (int) $row->document_id,
                documentName: (string) $row->document_name,
                page: (int) $row->page,
                similarity: isset($vectors[$pageCardId]) ? (float) $vectors[$pageCardId]->similarity : $textFloor,
                score: (float) $fusedRow['score'],
                origins: array_keys($fusedRow['channels']),
                channels: $fusedRow['channels'],
            );
        }

        $hits = $this->boostByIntent($hits, $query->intents());
        $hits = $this->boostByGeo($hits, $query->userCountryId, $query->userRegionIds);

        return collect($hits)
            ->filter(fn (SearchHit $hit) => $hit->similarity >= $minSimilarity)
            ->sortByDesc(fn (SearchHit $hit) => $hit->score)
            ->take($limit)
            ->values();
    }

    /**
     * Raw per-channel rankings, before fusion.
     *
     * The fused list alone cannot show which channel found what, and that is
     * exactly what has to be inspected when a result looks wrong: a page that
     * only full text found is a different problem from a page that three
     * channels agree on.
     *
     * @return array{question: Collection<int, \stdClass>, summary: Collection<int, \stdClass>, intent: Collection<int, \stdClass>, fts: Collection<int, \stdClass>}
     */
    public function channels(SearchQuery $query): array
    {
        $limit = (int) config('kb.search.limit', 20);

        return [
            'question' => $this->vectorScores($query->vector, ['question'], $query->lang, $limit, $query->scopePageIds),
            'summary' => $this->vectorScores($query->vector, ['summary'], $query->lang, $limit, $query->scopePageIds),
            'intent' => $this->intentScores($query->intentVector, $query->knowledge(), $query->lang, $limit, $query->scopePageIds),
            'fts' => $this->textScores($query->text, $query->mustTerms(), $query->lang, $limit, $query->scopePageIds),
        ];
    }

    /**
     * @param  array<int, float>  $queryVector
     * @param  array<int, string>  $kinds
     * @param  array<int, int>  $scopePageIds
     * @return Collection<int, \stdClass>
     */
    private function vectorScores(array $queryVector, array $kinds, ?string $lang, int $limit, array $scopePageIds): Collection
    {
        if ($queryVector === []) {
            return collect();
        }

        $vector = '['.implode(',', $queryVector).']';
        $minSimilarity = (float) config('kb.search.min_similarity', 0.35);

        $query = $this->baseVectorQuery($kinds, $lang, $limit, $scopePageIds)
            ->selectRaw('max(1 - (v.embedding <=> ?::vector)) as similarity', [$vector])
            ->havingRaw('max(1 - (v.embedding <=> ?::vector)) >= ?', [$vector, $minSimilarity]);

        return $query->get();
    }

    /**
     * @param  array<int, float>|null  $intentVector
     * @param  array<int, int>  $scopePageIds
     * @return Collection<int, \stdClass>
     */
    private function intentScores(?array $intentVector, string $knowledge, ?string $lang, int $limit, array $scopePageIds): Collection
    {
        if ($intentVector === null || $intentVector === []) {
            return collect();
        }

        $vector = '['.implode(',', $intentVector).']';
        $minSimilarity = (float) config('kb.search.min_similarity', 0.35);

        // The phrase variant that matches the query's knowledge state keeps full
        // weight; the other one is discounted instead of being thrown away.
        $weightUnknown = $knowledge === 'known' ? 0.5 : 1.0;
        $weightKnown = $knowledge === 'known' ? 1.0 : 0.5;

        $query = $this->baseVectorQuery(['intent'], $lang, $limit, $scopePageIds)
            ->selectRaw(
                "max((1 - (v.embedding <=> ?::vector)) * (case when v.ref_key like '%:unknown' then ?::float else ?::float end)) as similarity",
                [$vector, $weightUnknown, $weightKnown],
            )
            ->havingRaw('max(1 - (v.embedding <=> ?::vector)) >= ?', [$vector, $minSimilarity]);

        return $query->get();
    }

    /**
     * @param  array<int, string>  $kinds
     * @param  array<int, int>  $scopePageIds
     */
    private function baseVectorQuery(array $kinds, ?string $lang, int $limit, array $scopePageIds): Builder
    {
        $query = DB::table('page_card_vectors as v')
            ->join('page_cards as c', 'c.id', '=', 'v.page_card_id')
            ->join('document_pages as p', 'p.id', '=', 'c.document_page_id')
            ->join('documents as d', 'd.id', '=', 'p.document_id')
            ->select([
                'c.id as page_card_id',
                'c.document_page_id',
                'p.document_id',
                'd.name as document_name',
                'p.page',
            ])
            ->whereIn('v.kind', $kinds)
            ->where('c.status', PageCard::STATUS_READY)
            ->where('c.include', true)
            ->where('c.review_status', '!=', PageCard::REVIEW_STATUS_DISABLED)
            ->where('p.active', true)
            ->where('d.active', true)
            ->groupBy('c.id', 'c.document_page_id', 'p.document_id', 'd.name', 'p.page')
            ->orderByDesc('similarity')
            ->limit($limit);

        if ($lang) {
            $query->where(function ($q) use ($lang) {
                $q->where('d.lang', $lang)->orWhereNull('d.lang');
            });
        }

        if ($scopePageIds !== []) {
            $query->whereIn('p.id', array_values(array_map('intval', $scopePageIds)));
        }

        return $query;
    }

    /**
     * Full text is a recall channel: terms are OR-ed and the ranking
     * (ts_rank_cd) decides, so one exact code still surfaces a page that never
     * matches the rest of the question. Exact terms from the plan are quoted as
     * phrases; everyday words shorter than three characters are dropped.
     *
     * @param  array<int, string>  $mustTerms
     * @param  array<int, int>  $scopePageIds
     * @return Collection<int, \stdClass>
     */
    private function textScores(?string $queryText, array $mustTerms, ?string $lang, int $limit, array $scopePageIds): Collection
    {
        $tsQuery = $this->textQuery((string) $queryText, $mustTerms);

        if ($tsQuery === '') {
            return collect();
        }

        $query = DB::table('page_cards as c')
            ->join('document_pages as p', 'p.id', '=', 'c.document_page_id')
            ->join('documents as d', 'd.id', '=', 'p.document_id')
            ->select([
                'c.id as page_card_id',
                'c.document_page_id',
                'p.document_id',
                'd.name as document_name',
                'p.page',
            ])
            ->selectRaw("ts_rank_cd(c.search_vector, websearch_to_tsquery('simple', ?)) as rank", [$tsQuery])
            ->whereRaw("c.search_vector @@ websearch_to_tsquery('simple', ?)", [$tsQuery])
            ->where('c.status', PageCard::STATUS_READY)
            ->where('c.include', true)
            ->where('c.review_status', '!=', PageCard::REVIEW_STATUS_DISABLED)
            ->where('p.active', true)
            ->where('d.active', true)
            ->orderByDesc('rank')
            ->limit($limit);

        if ($lang) {
            $query->where(function ($q) use ($lang) {
                $q->where('d.lang', $lang)->orWhereNull('d.lang');
            });
        }

        if ($scopePageIds !== []) {
            $query->whereIn('p.id', array_values(array_map('intval', $scopePageIds)));
        }

        return $query->get();
    }

    /**
     * @param  array<int, string>  $mustTerms
     */
    private function textQuery(string $queryText, array $mustTerms): string
    {
        $terms = [];

        foreach ($mustTerms as $term) {
            $term = trim(str_replace('"', '', $term));

            if ($term !== '') {
                $terms[] = '"'.$term.'"';
            }
        }

        foreach (preg_split('/\s+/u', trim($queryText)) ?: [] as $word) {
            $word = trim((string) preg_replace('/[^\p{L}\p{N}\.\-]/u', '', $word));

            if (mb_strlen($word) >= 3) {
                $terms[] = '"'.$word.'"';
            }
        }

        return implode(' or ', array_slice(array_values(array_unique($terms)), 0, 12));
    }

    /**
     * Cards that declare the query intent get a small bounded boost. It never
     * replaces the measured score, it only breaks ties.
     *
     * @param  array<int, SearchHit>  $hits
     * @param  array<int, string>  $intents
     * @return array<int, SearchHit>
     */
    private function boostByIntent(array $hits, array $intents): array
    {
        $intents = array_values(array_filter($intents, fn (string $code) => $code !== ''));

        if ($hits === [] || $intents === []) {
            return $hits;
        }

        $boost = (float) config('kb.intent_boost', 1.2);
        $cards = DB::table('page_cards')->whereIn('id', array_keys($hits))->pluck('intents', 'id');

        foreach ($cards as $id => $raw) {
            $declared = is_array($raw) ? $raw : json_decode((string) $raw, true);
            $codes = is_array($declared)
                ? array_map(fn ($intent) => is_array($intent) ? (string) ($intent['code'] ?? '') : (string) $intent, $declared)
                : [];

            if (array_intersect($intents, $codes) !== [] && isset($hits[(int) $id])) {
                $hit = $hits[(int) $id];
                $hits[(int) $id] = $hit->withScore($hit->score * $boost, 'intent_boost');
            }
        }

        return $hits;
    }

    /**
     * @param  array<int, SearchHit>  $hits
     * @param  array<int, int>  $userRegionIds
     * @return array<int, SearchHit>
     */
    private function boostByGeo(array $hits, ?int $userCountryId, array $userRegionIds): array
    {
        $countryBoost = (float) config('kb.geo.country_boost', 1.3);
        $regionBoost = (float) config('kb.geo.region_boost', 1.25);

        if ($countryBoost < 1.0 || $regionBoost < 1.0) {
            throw new InvalidArgumentException('Geo boosts must be 1.0 or higher.');
        }

        if ($hits === [] || ($userCountryId === null && $userRegionIds === [])) {
            return $hits;
        }

        $documents = DB::table('documents')
            ->whereIn('id', array_values(array_unique(array_map(fn (SearchHit $hit) => $hit->documentId, $hits))))
            ->get(['id', 'country_id', 'region_id'])
            ->keyBy('id');

        $userRegionIds = array_values(array_unique(array_map('intval', $userRegionIds)));

        foreach ($hits as $key => $hit) {
            $document = $documents->get($hit->documentId);

            if ($document === null) {
                throw new RuntimeException('Page card '.$hit->pageCardId.' points to a missing document.');
            }

            $score = $hit->score;

            if ($userCountryId !== null && $document->country_id !== null && (int) $document->country_id === $userCountryId) {
                $score *= $countryBoost;
                $hit = $hit->withScore($score, 'geo_country');
            }

            if ($userRegionIds !== [] && $document->region_id !== null && in_array((int) $document->region_id, $userRegionIds, true)) {
                $hit = $hit->withScore($score * $regionBoost, 'geo_region');
            }

            $hits[$key] = $hit;
        }

        return $hits;
    }
}
