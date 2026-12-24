<?php

namespace App\Models;

use App\Enums\BinProblemSource;
use App\Enums\BinProblemStatus;
use App\Enums\BinProblemType;
use App\Enums\BinReportReview;
use App\Models\Concerns\RecordsAudit;
use App\Services\LiveRecords;
use App\Services\SmartBins\Alerts\BinAlertNotifier;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * A problem with a bin, reported by staff or a collector (STEP 14): damaged, blocked, lid
 * broken, overflowing or other. open_key ("bin:type") is set while open or in progress and is
 * UNIQUE, so the same open problem is never reported twice. The photo is on the private disk.
 *
 * STEP 15: residents report too (source resident, type full …). Every resident reporting the same
 * open problem joins this row as a SmartBinProblemReporter (reporter_count). A resident report is
 * "not confirmed" until staff or a collector at the bin review it (review_result). It never sets a
 * level: confirming a full or overflowing report saves a real reading (confirmed_reading_id).
 */
class SmartBinProblemReport extends Model
{
    use RecordsAudit;

    protected $fillable = ['type', 'description'];

    protected static function booted(): void
    {
        // STEP 14: live updates on the `smart-bins` channel.
        // STEP 16: residents who reported it hear once that the bin was emptied or fixed.
        static::updated(function (self $m) {
            if ($m->wasChanged('status') && $m->status === BinProblemStatus::Resolved && $m->reporter_count > 0) {
                DB::afterCommit(fn () => rescue(fn () => app(BinAlertNotifier::class)->residentsFixed($m)));
            }
        });
        static::saved(function (self $m) {
            app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'problem');
            // STEP 15: residents who reported it see the result change live.
            if ($m->source === BinProblemSource::Resident || $m->reporter_count > 0) {
                app(LiveRecords::class)->touched('bin-reports', $m->id, SmartBinProblemReporter::query()->where('problem_report_id', $m->id)->pluck('user_id')->all());
            }
        });
    }

    protected function casts(): array
    {
        return [
            'type' => BinProblemType::class,
            'status' => BinProblemStatus::class,
            'resolved_at' => 'datetime',
            'source' => BinProblemSource::class,
            'review_result' => BinReportReview::class,
            'reviewed_at' => 'datetime',
            'reporter_count' => 'integer',
            'far_reporter_count' => 'integer',
            'confirmed_level' => 'integer',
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

    /** STEP 15: each resident in this group. */
    public function reporters(): HasMany
    {
        return $this->hasMany(SmartBinProblemReporter::class, 'problem_report_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withTrashed();
    }

    public function confirmedReading(): BelongsTo
    {
        return $this->belongsTo(SmartBinReading::class, 'confirmed_reading_id');
    }

    /** A resident report nobody has checked yet: shown as "Reported full, not confirmed". */
    public function awaitingReview(): bool
    {
        return $this->review_result === null && $this->status === BinProblemStatus::Open && $this->source === BinProblemSource::Resident;
    }

    /** "Reported full, not confirmed" / "Confirmed" / … for staff and collectors. */
    public function reviewLabel(): string
    {
        return match (true) {
            $this->review_result === BinReportReview::Confirmed => 'Confirmed',
            $this->review_result === BinReportReview::Rejected => 'Not confirmed',
            $this->source === BinProblemSource::Resident => 'Reported '.mb_strtolower($this->type->label()).', not confirmed',
            default => 'Reported by staff',
        };
    }

    public static function openKey(int $binId, BinProblemType|string $type): string
    {
        return $binId.':'.($type instanceof BinProblemType ? $type->value : $type);
    }
}
