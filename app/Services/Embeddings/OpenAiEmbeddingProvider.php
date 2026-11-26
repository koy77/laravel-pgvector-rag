<?php

declare(strict_types=1);

namespace App\Services\Embeddings;

use App\Contracts\EmbeddingProvider;
use Illuminate\Support\Facades\Log;
use OpenAI;
use OpenAI\Client;
use RuntimeException;
use Throwable;

/**
 * Production embedding backend.
 *
 * The dimension is requested explicitly: a corpus and its queries must live in
 * one vector space, and the migration that creates the column is generated from
 * the same config value.
 */
class OpenAiEmbeddingProvider implements EmbeddingProvider
{
    private Client $client;

    private string $model;

    public function __construct(private int $dimensions = 1024)
    {
        $key = (string) config('services.openai.key');

        if ($key === '') {
            throw new RuntimeException('Missing OPENAI_API_KEY for the embedding provider.');
        }

        $this->client = OpenAI::client($key);
        $this->model = (string) config('kb.embeddings.openai_model', 'text-embedding-3-large');
    }

    public function embed(string $text, string $task = self::TASK_DOCUMENT): ?array
    {
        $result = $this->embedMany([$text], $task);

        return $result['vectors'] === []
            ? null
            : ['vector' => $result['vectors'][0], 'tokens' => $result['tokens'], 'model' => $this->model];
    }

    public function embedMany(array $texts, string $task = self::TASK_DOCUMENT): array
    {
        $texts = array_values(array_map(fn ($text) => trim((string) $text), $texts));
        $positions = [];

        foreach ($texts as $index => $text) {
            if ($text !== '') {
                $positions[$index] = $text;
            }
        }

        if ($positions === []) {
            return ['vectors' => [], 'tokens' => 0, 'model' => $this->model];
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $response = $this->client->embeddings()->create([
                    'model' => $this->model,
                    'input' => array_values($positions),
                    'dimensions' => $this->dimensions,
                ]);

                $vectors = array_fill(0, count($texts), []);
                $responseVectors = [];

                foreach ($response->embeddings as $embedding) {
                    $responseVectors[] = $embedding->embedding;
                }

                foreach (array_keys($positions) as $offset => $originalIndex) {
                    $vectors[$originalIndex] = $responseVectors[$offset] ?? [];
                }

                return [
                    'vectors' => $vectors,
                    'tokens' => (int) $response->usage->totalTokens,
                    'model' => $this->model,
                ];
            } catch (Throwable $e) {
                $rateLimited = str_contains(mb_strtolower($e->getMessage()), 'rate limit');

                if ($rateLimited && $attempt < 2) {
                    Log::warning('Embedding request rate limited; retrying.', ['attempt' => $attempt + 1]);
                    sleep(5 * ($attempt + 1));

                    continue;
                }

                Log::error('Embedding request failed.', [
                    'attempt' => $attempt + 1,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                throw $e;
            }
        }

        return ['vectors' => [], 'tokens' => 0, 'model' => $this->model];
    }

    public function model(): string
    {
        return $this->model;
    }

    public function dimensions(): int
    {
        return $this->dimensions;
    }
}
