<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One status change of a collection request or one of its runs (STEP 10), with who made it
 * and why. Append-only. Events: status, rescheduled, assignment, missed_report, note.
 */
class CollectionStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'collection_id',
        'changed_by',
        'event',
        'old_status',
        'new_status',
        'notes',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Collection status history is append-only.'));
        static::deleting(fn () => throw new LogicException('Collection status history cannot be deleted.'));
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
