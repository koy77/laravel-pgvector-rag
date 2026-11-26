<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A page card is what retrieval actually searches: a page distilled into a
 * question it answers, a summary, the raw body and the intents it serves.
 *
 * Vectors live in a separate table because one card has several of them —
 * question, summary and one per declared intent — and because a card can be
 * re-indexed with a different model without touching this row.
 */
/**
 * @property array<int, array{code: string}>|null $intents
 */
class PageCard extends Model
{
    public const STATUS_READY = 'ready';

    public const REVIEW_STATUS_DISABLED = 'disabled';

    protected $fillable = [
        'document_page_id', 'question', 'summary', 'body', 'intents',
        'status', 'include', 'review_status',
    ];

    protected function casts(): array
    {
        return [
            'intents' => 'array',
            'include' => 'boolean',
        ];
    }

    /** @return BelongsTo<DocumentPage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(DocumentPage::class, 'document_page_id');
    }

    /** @return HasMany<PageCardVector, $this> */
    public function vectors(): HasMany
    {
        return $this->hasMany(PageCardVector::class);
    }

    /** @return array<int, string> */
    public function intentCodes(): array
    {
        /** @var array<int, array{code: string}> $intents */
        $intents = $this->intents ?? [];

        return array_values(array_map(fn (array $intent) => $intent['code'], $intents));
    }
}
