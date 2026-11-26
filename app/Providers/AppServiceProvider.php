<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\EmbeddingProvider;
use App\Contracts\JsonCompletionClient;
use App\Services\Chat\TurnPlanner;
use App\Services\Embeddings\LocalHashEmbeddingProvider;
use App\Services\Embeddings\OpenAiEmbeddingProvider;
use App\Services\Llm\NullJsonCompletionClient;
use App\Services\Llm\OpenAiJsonCompletionClient;
use App\Services\Search\ReciprocalRankFusion;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EmbeddingProvider::class, function () {
            $dimensions = (int) config('kb.embeddings.dimensions', 1024);

            return config('kb.embeddings.provider') === 'openai'
                ? new OpenAiEmbeddingProvider($dimensions)
                : new LocalHashEmbeddingProvider($dimensions);
        });

        $this->app->bind(JsonCompletionClient::class, fn () => config('services.openai.key')
            ? new OpenAiJsonCompletionClient
            : new NullJsonCompletionClient);

        $this->app->bind(TurnPlanner::class, fn ($app) => new TurnPlanner(
            $app->make(JsonCompletionClient::class),
            (string) config('kb.planner.model', 'gpt-4o-mini'),
            $app->make(LoggerInterface::class),
        ));

        $this->app->singleton(ReciprocalRankFusion::class);
    }
}
