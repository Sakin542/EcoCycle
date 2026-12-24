<?php

namespace App\Models;

use App\Enums\ProcessingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One status change of a recycling record (STEP 17). History: never edited or deleted. */
class RecyclingProcessingLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['note'];

    protected function casts(): array
    {
        return [
            'old_status' => ProcessingStatus::class,
            'new_status' => ProcessingStatus::class,
            'recycled_weight' => 'float',
            'rejected_weight' => 'float',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Processing history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Processing history cannot be deleted.'));
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
