<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Search\ReciprocalRankFusion;
use PHPUnit\Framework\TestCase;

final class ReciprocalRankFusionTest extends TestCase
{
    public function test_score_follows_the_weighted_rrf_formula(): void
    {
        $fused = (new ReciprocalRankFusion)->fuse(['question' => [10, 20]], ['question' => 1.0], 60);

        self::assertEqualsWithDelta(1 / 61, $fused[10]['score'], 1e-12);
        self::assertEqualsWithDelta(1 / 62, $fused[20]['score'], 1e-12);
        self::assertSame([10, 20], array_keys($fused));
    }

    public function test_a_document_found_by_two_channels_outranks_a_single_channel_top_hit(): void
    {
        $fused = (new ReciprocalRankFusion)->fuse(
            ['question' => [1, 2], 'fts' => [2, 3]],
            ['question' => 1.0, 'fts' => 0.5],
            60,
        );

        // 1/62 + 0.5/61 > 1/61: agreement beats a marginal single-channel lead.
        self::assertSame([2, 1, 3], array_keys($fused));
        self::assertSame(['question', 'fts'], array_keys($fused[2]['channels']));
        self::assertSame(1, $fused[2]['channels']['fts']['rank']);
    }

    public function test_channel_weight_scales_its_contribution(): void
    {
        $fused = (new ReciprocalRankFusion)->fuse(['intent' => [7]], ['intent' => 0.6], 60);

        self::assertEqualsWithDelta(0.6 / 61, $fused[7]['score'], 1e-12);
    }

    public function test_ties_break_on_the_best_rank(): void
    {
        $fused = (new ReciprocalRankFusion)->fuse(
            ['question' => [1], 'fts' => [2]],
            ['question' => 1.0, 'fts' => 1.0],
            60,
        );

        self::assertSame([1, 2], array_keys($fused));
    }

    public function test_zero_and_negative_k_are_normalised(): void
    {
        $fusion = new ReciprocalRankFusion;

        self::assertSame([5 => $fusion->fuse(['q' => [5]], [], 0)[5]], [5 => $fusion->fuse(['q' => [5]], [], -10)[5]]);
        self::assertEqualsWithDelta(1.0, $fusion->fuse(['q' => [5]], [], 0)[5]['score'], 1e-12);
    }

    public function test_unknown_channel_weight_defaults_to_one(): void
    {
        $fused = (new ReciprocalRankFusion)->fuse(['custom' => [3]], [], 60);

        self::assertEqualsWithDelta(1 / 61, $fused[3]['score'], 1e-12);
    }
}
