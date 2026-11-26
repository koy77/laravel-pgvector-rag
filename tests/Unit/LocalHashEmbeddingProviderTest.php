<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Contracts\EmbeddingProvider;
use App\Services\Embeddings\LocalHashEmbeddingProvider;
use PHPUnit\Framework\TestCase;

final class LocalHashEmbeddingProviderTest extends TestCase
{
    public function test_it_returns_a_normalised_vector_of_the_configured_width(): void
    {
        $provider = new LocalHashEmbeddingProvider(256);
        $result = $provider->embed('controller error E21');

        self::assertNotNull($result);
        self::assertCount(256, $result['vector']);
        self::assertSame('local-hash-v1-256', $result['model']);
        self::assertEqualsWithDelta(1.0, sqrt(array_sum(array_map(fn (float $v) => $v * $v, $result['vector']))), 1e-9);
        self::assertSame(256, $provider->dimensions());
    }

    public function test_the_same_text_always_produces_the_same_vector(): void
    {
        $a = (new LocalHashEmbeddingProvider(128))->embed('pressure switch setting');
        $b = (new LocalHashEmbeddingProvider(128))->embed('pressure switch setting');

        self::assertSame($a['vector'], $b['vector']);
    }

    public function test_related_text_scores_higher_than_unrelated_text(): void
    {
        $provider = new LocalHashEmbeddingProvider(1024);
        $query = $provider->embed('motor overheating shutdown', EmbeddingProvider::TASK_QUERY)['vector'];
        $related = $provider->embed('the motor shuts down when the heatsink overheats')['vector'];
        $unrelated = $provider->embed('how to set the start pressure on the pressure switch')['vector'];

        self::assertGreaterThan($this->cosine($query, $unrelated), $this->cosine($query, $related));
    }

    public function test_embed_many_keeps_positions_and_counts_tokens(): void
    {
        $provider = new LocalHashEmbeddingProvider(64);
        $result = $provider->embedMany(['first text', '', 'third text']);

        self::assertCount(3, $result['vectors']);
        self::assertNotSame([], $result['vectors'][0]);
        self::assertSame([], $result['vectors'][1]);
        self::assertNotSame([], $result['vectors'][2]);
        self::assertGreaterThan(0, $result['tokens']);
    }

    /**
     * @param  array<int, float>  $a
     * @param  array<int, float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        $dot = 0.0;

        foreach ($a as $index => $value) {
            $dot += $value * $b[$index];
        }

        return $dot;
    }
}
