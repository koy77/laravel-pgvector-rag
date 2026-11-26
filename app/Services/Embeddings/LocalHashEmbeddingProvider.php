<?php

declare(strict_types=1);

namespace App\Services\Embeddings;

use App\Contracts\EmbeddingProvider;

/**
 * Deterministic, dependency-free embeddings: hashed bag of words with
 * sub-linear term frequency, L2-normalised.
 *
 * It is not a semantic model, and it does not pretend to be one. It exists so
 * the demo and the test suite exercise the real retrieval path — SQL, channel
 * fusion, RRF, ranking — with no API key, no network and a stable output across
 * machines. Cosine similarity over these vectors approximates lexical overlap,
 * which is exactly what is needed to show how the text channel and the vector
 * channels disagree and how fusion resolves that.
 */
class LocalHashEmbeddingProvider implements EmbeddingProvider
{
    public function __construct(private int $dimensions = 1024) {}

    public function embed(string $text, string $task = self::TASK_DOCUMENT): ?array
    {
        $vector = $this->vector($text);

        return ['vector' => $vector, 'tokens' => $this->tokenCount($text), 'model' => $this->model()];
    }

    public function embedMany(array $texts, string $task = self::TASK_DOCUMENT): array
    {
        $vectors = [];
        $tokens = 0;

        foreach (array_values($texts) as $index => $text) {
            $vectors[$index] = $this->vector((string) $text);
            $tokens += $this->tokenCount((string) $text);
        }

        return ['vectors' => $vectors, 'tokens' => $tokens, 'model' => $this->model()];
    }

    public function model(): string
    {
        return 'local-hash-v1-'.$this->dimensions;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }

    /** @return array<int, float> */
    private function vector(string $text): array
    {
        $tokens = $this->tokens($text);

        if ($tokens === []) {
            return [];
        }

        $vector = array_fill(0, $this->dimensions, 0.0);
        $counts = [];

        foreach ($tokens as $token) {
            $counts[$token] = ($counts[$token] ?? 0) + 1;
        }

        foreach ($counts as $token => $count) {
            $token = (string) $token;
            $bucket = crc32($token) % $this->dimensions;
            $sign = (crc32('sign:'.$token) % 2) === 0 ? 1.0 : -1.0;
            $vector[$bucket] += $sign * (1.0 + log($count));
        }

        $norm = sqrt(array_sum(array_map(fn (float $value) => $value * $value, $vector)));

        if ($norm <= 0.0) {
            return $vector;
        }

        return array_map(fn (float $value) => $value / $norm, $vector);
    }

    /** @return array<int, string> */
    private function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '';
        $parts = preg_split('/\s+/u', trim($text)) ?: [];

        return array_values(array_filter(
            array_map(fn (string $word) => mb_substr(rtrim($word, 's'), 0, 40), $parts),
            fn (string $word) => $word !== '' && mb_strlen($word) > 1,
        ));
    }

    private function tokenCount(string $text): int
    {
        return count($this->tokens($text));
    }
}
