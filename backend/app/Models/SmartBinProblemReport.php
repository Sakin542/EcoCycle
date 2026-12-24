<?php

namespace App\Models;

use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A problem with a bin, reported by staff or a collector (STEP 14): damaged, blocked, lid
 * broken, overflowing or other. open_key ("bin:type") is set while open or in progress and is
 * UNIQUE, so the same open problem is never reported twice. The photo is on the private disk.
 */
class SmartBinProblemReport extends Model
{
    use RecordsAudit;

    protected $fillable = ['type', 'description'];

    protected static function booted(): void
    {
        // STEP 14: live updates on the `smart-bins` channel.
        static::saved(fn (self $m) => app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'problem'));
    }

    protected function casts(): array
    {
        return [
            'type' => BinProblemType::class,
            'status' => BinProblemStatus::class,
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

    /** The maintenance job made from this report, if any (the latest). */
    public function maintenance(): HasOne
    {
        return $this->hasOne(SmartBinMaintenanceRecord::class, 'problem_report_id')->latestOfMany();
    }

    public static function openKey(int $binId, BinProblemType|string $type): string
    {
        return $binId.':'.($type instanceof BinProblemType ? $type->value : $type);
    }
}
