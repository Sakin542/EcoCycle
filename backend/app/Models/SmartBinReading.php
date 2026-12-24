<?php

namespace App\Models;

use App\Enums\BinReadingSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One fill-level reading of a smart bin (STEP 14): the level, when, who and its source.
 * History cannot be edited: a wrong value is corrected by a new reading with a note.
 */
class SmartBinReading extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'fill_percentage',
        'recorded_at',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'fill_percentage' => 'integer',
            'recorded_at' => 'datetime',
            'source' => BinReadingSource::class,
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Bin readings cannot be changed; add a new reading with a note.'));
        static::deleting(fn () => throw new LogicException('Bin readings cannot be deleted.'));
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by')->withTrashed();
    }
}
