<?php

namespace App\Models;

use App\Enums\RecurringGenerationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One occurrence of a recurring pickup: generated, skipped (holiday, slot closed) or failed,
 * with the reason. Unique per schedule and date: the idempotency key for generation.
 */
class RecurringPickupGeneration extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'date',
            'generation_status' => RecurringGenerationStatus::class,
            'created_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(RecurringPickupSchedule::class, 'recurring_pickup_schedule_id');
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }
}
