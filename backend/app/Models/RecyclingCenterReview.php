<?php

namespace App\Models;

use App\Enums\ReviewStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A resident's review of a center whose staff received their waste (STEP 17). One per center
 * and resident (UNIQUE). The manager replies once; only an admin hides it, with a reason.
 */
class RecyclingCenterReview extends Model
{
    use RecordsAudit;

    protected $fillable = ['rating', 'comment'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'status' => ReviewStatus::class,
            'replied_at' => 'datetime',
            'hidden_at' => 'datetime',
        ];
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function replier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by')->withTrashed();
    }

    public function reports(): HasMany
    {
        return $this->hasMany(RecyclingCenterReviewReport::class, 'review_id');
    }
}
