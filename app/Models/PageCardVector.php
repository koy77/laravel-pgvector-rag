<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PageCardVector extends Model
{
    protected $fillable = ['page_card_id', 'kind', 'ref_key', 'model', 'embedding'];

    /** @return BelongsTo<PageCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(PageCard::class, 'page_card_id');
    }
}
