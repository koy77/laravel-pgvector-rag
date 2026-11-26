<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * One contract for every embedding backend.
 *
 * Production runs OpenAI; Gemini is a drop-in alternative; the local hashing
 * provider exists so the demo and the test suite run with no API key. Because
 * vectors are stored per model, switching the provider re-indexes the corpus
 * instead of silently mixing two incompatible spaces.
 */
interface EmbeddingProvider
{
    public const TASK_DOCUMENT = 'document';

    public const TASK_QUERY = 'query';

    /**
     * @return array{vector: array<int, float>, tokens: int|null, model: string}|null
     */
    public function embed(string $text, string $task = self::TASK_DOCUMENT): ?array;

    /**
     * @param  array<int, string>  $texts
     * @return array{vectors: array<int, array<int, float>>, tokens: int|null, model: string}
     */
    public function embedMany(array $texts, string $task = self::TASK_DOCUMENT): array;

    public function model(): string;

    public function dimensions(): int;
}
