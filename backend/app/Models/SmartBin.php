<?php

namespace App\Models;

use App\Enums\BinCondition;
use App\Enums\BinFreshness;
use App\Enums\BinType;
use App\Enums\InspectionStatus;
use App\Enums\SmartBinStatus;
use App\Models\Concerns\RecordsAudit;
use App\Services\SmartBins\SmartBinBroadcaster;
use App\Services\SmartBins\SmartBinReadingService;
use Database\Factories\SmartBinFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A street, community or household bin (STEP 14). People enter its fill level; the latest
 * level is kept here and every reading in smart_bin_readings. Its location is its own
 * (division … area, latitude / longitude): address_id is a legacy column and is not used.
 *
 * Staff changes are audited. Reading updates (level, last reading, emptied, full ↔ active)
 * are saved quietly by SmartBinReadingService, so routine readings stay out of the audit log.
 */
class SmartBin extends Model
{
    /** @use HasFactory<SmartBinFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** bin_code, status, level, reading times and photo are set by the services, not mass assignment. */
    protected $fillable = [
        'name',
        'bin_type',
        'waste_category_id',
        'latitude',
        'longitude',
        'division',
        'district',
        'upazila',
        'area',
        'location_note',
        'capacity',
        'manufacturer',
        'model',
        'serial_number',
        'installed_at',
        'notes',
        'update_limit_hours',
    ];

    protected $attributes = [
        'status' => 'active',
        'bin_type' => 'street',
    ];

    protected function casts(): array
    {
        return [
            'status' => SmartBinStatus::class,
            'bin_type' => BinType::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'capacity' => 'decimal:2',
            'current_fill_percentage' => 'integer',
            'last_reading_at' => 'datetime',
            'last_emptied_at' => 'datetime',
            'installed_at' => 'date',
            'update_limit_hours' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // STEP 14: live updates on the `smart-bins` channel (readings save quietly and report themselves).
        static::saved(fn (SmartBin $b) => app(SmartBinBroadcaster::class)->touched($b->id, 'details'));
        static::deleted(fn (SmartBin $b) => app(SmartBinBroadcaster::class)->touched($b->id, 'archive'));
        static::restored(fn (SmartBin $b) => app(SmartBinBroadcaster::class)->touched($b->id, 'archive'));
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function readings(): HasMany
    {
        return $this->hasMany(SmartBinReading::class);
    }

    public function overflowEvents(): HasMany
    {
        return $this->hasMany(SmartBinOverflowEvent::class);
    }

    /** The overflow still going on, if any (at most one). */
    public function openOverflow(): HasOne
    {
        return $this->hasOne(SmartBinOverflowEvent::class)->whereNull('resolved_at');
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(SmartBinMaintenanceRecord::class);
    }

    public function problemReports(): HasMany
    {
        return $this->hasMany(SmartBinProblemReport::class);
    }

    /** STEP 15: the latest fill estimate (never a reading). */
    public function fillEstimate(): HasOne
    {
        return $this->hasOne(SmartBinFillEstimate::class);
    }

    public function inspectionSchedule(): HasOne
    {
        return $this->hasOne(SmartBinInspectionSchedule::class);
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(SmartBinInspection::class);
    }

    public function dueInspections(): HasMany
    {
        return $this->hasMany(SmartBinInspection::class)->where('status', InspectionStatus::Due->value);
    }

    /** STEP 16: alerts, and the unresolved ones. */
    public function alerts(): HasMany
    {
        return $this->hasMany(SmartBinAlert::class);
    }

    public function openAlerts(): HasMany
    {
        return $this->hasMany(SmartBinAlert::class)->whereIn('status', ['open', 'acknowledged']);
    }

    /** STEP 16: the active collection task (at most one). */
    public function activeTask(): HasOne
    {
        return $this->hasOne(SmartBinCollectionTask::class)->whereNotNull('active_bin_id');
    }

    /** Problem reports still open or in progress. */
    public function openProblems(): HasMany
    {
        return $this->hasMany(SmartBinProblemReport::class)->whereIn('status', ['open', 'in_progress']);
    }

    /** In use: active or full (not in maintenance, not inactive, not archived). */
    public function inService(): bool
    {
        return ! $this->trashed() && $this->status?->inService() === true;
    }

    /** Hours without a real reading before the bin counts as "no recent update". */
    public function updateLimitHours(): int
    {
        return $this->update_limit_hours ?: (int) config('ecocycle.bin_monitoring.stale_after_hours');
    }

    /**
     * STEP 15: up to date, no recent update or never updated, from last_reading_at only. NULL for
     * bins that are not tracked (maintenance, inactive, archived). A new bin gets one full limit
     * after it was installed (or added, whichever is later) before it counts as never updated.
     */
    public function freshness(?\DateTimeInterface $now = null): ?BinFreshness
    {
        if (! $this->inService()) {
            return null;
        }
        $now = $now ? Carbon::instance($now) : now();
        $limit = $this->updateLimitHours();
        if ($this->last_reading_at === null) {
            return $this->trackedSince()->copy()->addHours($limit)->lte($now) ? BinFreshness::NeverUpdated : BinFreshness::UpToDate;
        }

        return $this->last_reading_at->copy()->addHours($limit)->lt($now) ? BinFreshness::NoRecentUpdate : BinFreshness::UpToDate;
    }

    /** The later of when it was installed and when it was added to EcoCycle. */
    public function trackedSince(): Carbon
    {
        $created = $this->created_at ?? now();
        $installed = $this->installed_at?->copy()->startOfDay();

        return $installed && $installed->gt($created) ? $installed : $created;
    }

    /**
     * Bins residents may see: in use and not household bins (those are private).
     *
     * @param  Builder<SmartBin>  $query
     */
    public function scopePublicBins(Builder $query): void
    {
        $query->whereIn('status', [SmartBinStatus::Active->value, SmartBinStatus::Full->value])
            ->where('bin_type', '!=', BinType::Household->value);
    }

    /**
     * STEP 15: the same rule as freshness(), in SQL (for counts and filters).
     *
     * @param  Builder<SmartBin>  $query
     */
    public function scopeFreshness(Builder $query, BinFreshness $state, ?\DateTimeInterface $now = null): void
    {
        $now = ($now ? Carbon::instance($now) : now())->format('Y-m-d H:i:s');
        $default = (int) config('ecocycle.bin_monitoring.stale_after_hours');
        $limit = "DATE_SUB(?, INTERVAL COALESCE(update_limit_hours, {$default}) HOUR)";
        $since = 'GREATEST(created_at, COALESCE(installed_at, created_at))';
        $query->whereIn('status', [SmartBinStatus::Active->value, SmartBinStatus::Full->value]);
        match ($state) {
            BinFreshness::NeverUpdated => $query->whereNull('last_reading_at')->whereRaw("{$since} <= {$limit}", [$now]),
            BinFreshness::NoRecentUpdate => $query->whereNotNull('last_reading_at')->whereRaw("last_reading_at < {$limit}", [$now]),
            BinFreshness::UpToDate => $query->where(fn ($q) => $q->where(fn ($r) => $r->whereNull('last_reading_at')->whereRaw("{$since} > {$limit}", [$now]))
                ->orWhere(fn ($r) => $r->whereNotNull('last_reading_at')->whereRaw("last_reading_at >= {$limit}", [$now]))),
        };
    }

    /** How full it is, from the level and any open overflow event. */
    public function condition(): BinCondition
    {
        $open = $this->relationLoaded('openOverflow') ? $this->openOverflow !== null : $this->openOverflow()->exists();

        return BinCondition::fromLevel($this->last_reading_at ? $this->current_fill_percentage : null, $open);
    }

    /** One line for lists and the map: "Road 27 market, Dhanmondi, Dhaka". */
    public function locationText(): string
    {
        return implode(', ', array_filter([$this->location_note, $this->area, $this->upazila, $this->district]));
    }

    /**
     * In use (active or full) and at least almost full, or with an open overflow. Bins in
     * maintenance and inactive (or archived) bins never need emptying.
     *
     * @param  Builder<SmartBin>  $query
     */
    public function scopeNeedsEmptying(Builder $query, ?int $threshold = null): void
    {
        $threshold ??= (int) config('ecocycle.smart_bins.almost_full');
        $query->whereIn('status', [SmartBinStatus::Active->value, SmartBinStatus::Full->value])
            ->where(fn ($q) => $q->where(fn ($l) => $l->whereNotNull('last_reading_at')->where('current_fill_percentage', '>=', $threshold))
                ->orWhereHas('openOverflow'));
    }

    /** @param Builder<SmartBin> $query */
    public function scopeCondition(Builder $query, BinCondition $condition): void
    {
        $c = config('ecocycle.smart_bins');
        $level = fn ($q) => $q->whereNotNull('last_reading_at');
        match ($condition) {
            BinCondition::Overflowing => $query->where(fn ($q) => $q->whereHas('openOverflow')->orWhere(fn ($l) => $level($l)->where('current_fill_percentage', '>=', $c['overflowing']))),
            BinCondition::Full => $query->whereDoesntHave('openOverflow')->where($level)->whereBetween('current_fill_percentage', [$c['full'], $c['overflowing'] - 1]),
            BinCondition::AlmostFull => $query->whereDoesntHave('openOverflow')->where($level)->whereBetween('current_fill_percentage', [$c['almost_full'], $c['full'] - 1]),
            BinCondition::Normal => $query->whereDoesntHave('openOverflow')->where(fn ($q) => $q->whereNull('last_reading_at')->orWhere('current_fill_percentage', '<', $c['almost_full'])),
        };
    }

    /** A reading entered by the system (seeders, tests). People use SmartBinReadingService. */
    public function recordReading(int $fillPercentage, ?\DateTimeInterface $at = null): SmartBinReading
    {
        return app(SmartBinReadingService::class)->record($this, null, $fillPercentage, $at)['reading'];
    }
}
