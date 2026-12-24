<?php

namespace App\Models;

use App\Enums\SubmissionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One status change of a recycling submission (STEP 18). History: never edited or deleted. */
class RecyclingSubmissionHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['note'];

    protected function casts(): array
    {
        return [
            'old_status' => SubmissionStatus::class,
            'new_status' => SubmissionStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Submission history cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Submission history cannot be deleted.'));
    }

    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withTrashed();
    }
}
