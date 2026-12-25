<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * STEP 20: a report by a user or a flag from an automatic check (text rules, photo check) on a
 * listing, reuse post, message, review, offer, request or user. The owner is told the reason,
 * never who reported it (reported_by is hidden).
 */
class ContentFlag extends Model
{
    protected $fillable = [];

    protected $hidden = ['reported_by'];

    protected function casts(): array
    {
        return ['score' => 'decimal:3', 'reviewed_at' => 'datetime'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by')->withTrashed();
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id')->withTrashed();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }
}
