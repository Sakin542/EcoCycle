<?php

namespace App\Models;

use App\Enums\AlertSeverity;
use App\Enums\BinAlertStatus;
use App\Enums\BinAlertType;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A smart bin alert (STEP 16), written only by BinAlertService. open_key ("bin:type") and
 * level_key (bin id, for almost full / full / overflow) are set while unresolved and are
 * UNIQUE: one unresolved alert per bin and type, and one level alert per bin.
 */
class SmartBinAlert extends Model
{
    use RecordsAudit;

    protected $fillable = ['details'];

    protected static function booted(): void
    {
        static::saved(fn (self $a) => app(SmartBinBroadcaster::class)->touched($a->smart_bin_id, 'alert'));
    }

    protected function casts(): array
    {
        return [
            'type' => BinAlertType::class,
            'severity' => AlertSeverity::class,
            'status' => BinAlertStatus::class,
            'opened_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
            'level_at_open' => 'integer',
            'suppressed' => 'boolean',
        ];
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function acknowledger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by')->withTrashed();
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withTrashed();
    }

    public function isUnresolved(): bool
    {
        return $this->status !== BinAlertStatus::Resolved;
    }

    /** @param Builder<SmartBinAlert> $query */
    public function scopeUnresolved(Builder $query): void
    {
        $query->whereIn('status', [BinAlertStatus::Open->value, BinAlertStatus::Acknowledged->value]);
    }

    public static function openKey(int $binId, BinAlertType $type): string
    {
        return "{$binId}:{$type->value}";
    }
}
