<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Retrieval parameters
    |--------------------------------------------------------------------------
    |
    | Every number that shapes a search result lives here and nowhere else:
    | the fusion constant, per-channel weights, the minimum similarity gate and
    | the boost factors. All of them can be overridden from .env without a code
    | change, which is the whole point: retrieval is tuned against a corpus,
    | not guessed while writing a class.
    |
    */

    'search' => [
        'limit' => (int) env('KB_SEARCH_LIMIT', 20),
        'min_similarity' => (float) env('KB_MIN_SIMILARITY', 0.35),
    ],

    /*
    | Weighted reciprocal rank fusion. score(d) = Σ weight(channel) / (k + rank)
    | A question hit is the strongest signal, an intent hit narrows the topic,
    | full text anchors exact terms, the summary only breaks ties.
    */
    'rrf' => [
        'k' => (int) env('KB_RRF_K', 60),
        'weights' => [
            'question' => (float) env('KB_RRF_WEIGHT_QUESTION', 1.0),
            'intent' => (float) env('KB_RRF_WEIGHT_INTENT', 0.6),
            'fts' => (float) env('KB_RRF_WEIGHT_FTS', 0.5),
            'summary' => (float) env('KB_RRF_WEIGHT_SUMMARY', 0.25),
        ],
    ],

    /* Cards that declare the query intent get a small, bounded boost. */
    'intent_boost' => (float) env('KB_INTENT_BOOST', 1.2),

    /* Documents local to the reader's country / region rank slightly higher. */
    'geo' => [
        'country_boost' => (float) env('KB_GEO_COUNTRY_BOOST', 1.3),
        'region_boost' => (float) env('KB_GEO_REGION_BOOST', 1.25),
    ],

    'embeddings' => [
        'provider' => env('KB_EMBEDDING_PROVIDER', 'local'),
        'dimensions' => (int) env('KB_EMBEDDING_DIMENSIONS', 1024),
        'openai_model' => env('KB_OPENAI_EMBEDDING_MODEL', 'text-embedding-3-large'),
    ],

    'planner' => [
        'model' => env('KB_PLANNER_MODEL', 'gpt-4o-mini'),
    ],

];
