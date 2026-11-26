<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Contracts\JsonCompletionClient;

/**
 * Used when no API key is configured: the planner receives null, logs the
 * fallback and searches with the raw question. Retrieval keeps working; only
 * intent classification and query rewriting are lost.
 */
class NullJsonCompletionClient implements JsonCompletionClient
{
    public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
    {
        return null;
    }
}
