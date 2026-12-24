<?php

namespace App\Models;

use App\Enums\OverflowCause;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One overflow of a bin (STEP 14), from when it started until it was resolved. open_bin_id is
 * the bin id while open (UNIQUE), so a bin has at most one open event. Written only by
 * SmartBinReadingService.
 */
class SmartBinOverflowEvent extends Model
{
    protected $fillable = ['note'];

    protected static function booted(): void
    {
        // STEP 14: live updates on the `smart-bins` channel.
        static::saved(fn (self $m) => app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'overflow'));
    }

    protected function casts(): array
    {
        return [
            'cause' => OverflowCause::class,
            'highest_level' => 'integer',
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by')->withTrashed();
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    public function isOpen(): bool
    {
        return $this->resolved_at === null;
    }
}
