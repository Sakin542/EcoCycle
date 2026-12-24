<?php

namespace App\Models;

use App\Enums\ReviewReportStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A manager reports a review to the admins (STEP 17). One per review and person. */
class RecyclingCenterReviewReport extends Model
{
    protected $fillable = ['reason'];

    protected function casts(): array
    {
        return ['status' => ReviewReportStatus::class];
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenterReview::class, 'review_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by')->withTrashed();
    }
}
