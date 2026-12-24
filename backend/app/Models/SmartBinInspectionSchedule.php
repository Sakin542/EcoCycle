<?php

namespace App\Models;

use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * How often a bin is inspected (STEP 15): every N days from next_due_on, optionally by one
 * collector. One schedule per bin. The daily command creates the due inspections; completing
 * or skipping one sets next_due_on from that day.
 */
class SmartBinInspectionSchedule extends Model
{
    use RecordsAudit;

    /** `active` and next_due_on are set by BinInspectionService. */
    protected $fillable = ['every_days', 'collector_id'];

    protected static function booted(): void
    {
        static::saved(fn (self $m) => app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'inspection'));
    }

    protected function casts(): array
    {
        return [
            'every_days' => 'integer',
            'next_due_on' => 'date',
            'active' => 'boolean',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class)->withTrashed();
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(SmartBinInspection::class, 'schedule_id');
    }
}
