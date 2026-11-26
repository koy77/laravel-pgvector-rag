<?php

declare(strict_types=1);

namespace App\Services\Llm;

use App\Contracts\JsonCompletionClient;
use Illuminate\Support\Facades\Log;
use OpenAI;
use OpenAI\Client;
use RuntimeException;
use Throwable;

/**
 * One JSON object in, one decoded array out.
 *
 * The response is requested as a JSON object and decoded defensively: a model
 * that wraps the object in prose or fences must not crash a chat turn, so a
 * decode failure returns null and the caller falls back to its deterministic
 * path.
 */
class OpenAiJsonCompletionClient implements JsonCompletionClient
{
    private Client $client;

    public function __construct()
    {
        $key = (string) config('services.openai.key');

        if ($key === '') {
            throw new RuntimeException('Missing OPENAI_API_KEY for the JSON completion client.');
        }

        $this->client = OpenAI::client($key);
    }

    public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array
    {
        try {
            $response = $this->client->chat()->create([
                'model' => $model,
                'temperature' => $temperature,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userPrompt],
                ],
            ]);
        } catch (Throwable $e) {
            Log::error('JSON completion failed.', [
                'model' => $model,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'meta' => $meta,
            ]);

            return null;
        }

        $content = (string) ($response->choices[0]->message->content ?? '');
        $decoded = json_decode($content, true);

        if (! is_array($decoded)) {
            $start = strpos($content, '{');
            $end = strrpos($content, '}');

            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($content, $start, $end - $start + 1), true);
            }
        }

        return is_array($decoded) ? $decoded : null;
    }
}
