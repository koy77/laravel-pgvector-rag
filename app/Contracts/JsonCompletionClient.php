<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * The planner needs JSON, not prose. This contract is deliberately smaller
 * than a chat client: one system prompt, one user prompt, one decoded array
 * back. Tests replace it with a scripted fake, production binds an OpenAI
 * client.
 */
interface JsonCompletionClient
{
    /**
     * @param  array<string, mixed>  $meta  usage metadata (purpose, source ids)
     * @return array<string, mixed>|null
     */
    public function complete(string $systemPrompt, string $userPrompt, string $model, float $temperature = 0.0, array $meta = []): ?array;
}
