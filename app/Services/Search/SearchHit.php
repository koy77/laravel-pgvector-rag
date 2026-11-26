<?php

declare(strict_types=1);

namespace App\Services\Search;

/**
 * One ranked page card.
 *
 * A typed result instead of an anonymous object: the view, the console command
 * and the tests all read these fields, and a typo in a property name used to be
 * a silent null instead of an error. `origins` and `channels` keep the
 * provenance of the score, which is what makes a ranking explainable.
 */
final readonly class SearchHit
{
    /**
     * @param  array<int, string>  $origins
     * @param  array<string, array{rank: int, weight: float, score: float}>  $channels
     */
    public function __construct(
        public int $pageCardId,
        public int $documentPageId,
        public int $documentId,
        public string $documentName,
        public int $page,
        public float $similarity,
        public float $score,
        public array $origins = [],
        public array $channels = [],
    ) {}

    public function withScore(float $score, string $origin): self
    {
        $origins = $this->origins;
        $origins[] = $origin;

        return new self(
            pageCardId: $this->pageCardId,
            documentPageId: $this->documentPageId,
            documentId: $this->documentId,
            documentName: $this->documentName,
            page: $this->page,
            similarity: $this->similarity,
            score: $score,
            origins: $origins,
            channels: $this->channels,
        );
    }
}
