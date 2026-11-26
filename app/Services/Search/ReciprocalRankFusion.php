<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * Weighted reciprocal rank fusion.
 *
 * Channels produce ranked lists, and the fused score of a document is
 *
 *     score(d) = Σ  weight(channel) / (k + rank(d, channel))
 *
 * with rank starting at 1. The constant k (60 by default) flattens the curve so
 * that a single top hit does not dominate; the weight decides how much a
 * channel is trusted. This class knows nothing about SQL, models or embeddings,
 * which is what makes the ranking rules testable on their own.
 */
class ReciprocalRankFusion
{
    /**
     * @param  array<string, array<int, int|string>>  $rankedLists  channel => document ids, best first
     * @param  array<string, float>  $weights  channel => weight (default 1.0)
     * @return array<int|string, array{score: float, best_rank: int, channels: array<string, array{rank: int, weight: float, score: float}>}>
     */
    public function fuse(array $rankedLists, array $weights = [], int $k = 60): array
    {
        $k = max(0, $k);
        $fused = [];

        foreach ($rankedLists as $channel => $ids) {
            $weight = (float) ($weights[$channel] ?? 1.0);

            foreach (array_values($ids) as $position => $id) {
                $rank = $position + 1;
                $contribution = $weight / ($k + $rank);

                $fused[$id] ??= ['score' => 0.0, 'best_rank' => PHP_INT_MAX, 'channels' => []];
                $fused[$id]['score'] += $contribution;
                $fused[$id]['best_rank'] = min($fused[$id]['best_rank'], $rank);
                $fused[$id]['channels'][$channel] = [
                    'rank' => $rank,
                    'weight' => $weight,
                    'score' => $contribution,
                ];
            }
        }

        uasort($fused, function (array $a, array $b) {
            if ($a['score'] !== $b['score']) {
                return $a['score'] < $b['score'] ? 1 : -1;
            }

            return $a['best_rank'] <=> $b['best_rank'];
        });

        return $fused;
    }
}
