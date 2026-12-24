<?php

namespace App\Models;

use App\Enums\BinProblemType;
use App\Services\LiveRecords;
use App\Services\SmartBins\SmartBinBroadcaster;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One resident's "bin is full" (or damaged …) report (STEP 15). Residents reporting the same
 * open problem are grouped under one smart_bin_problem_reports row; each keeps their own photo,
 * note and (only if shared) phone location here. UNIQUE (problem_report_id, user_id): a
 * resident reports an open problem once. The photo is private and has no location data.
 */
class SmartBinProblemReporter extends Model
{
    protected $fillable = ['note'];

    protected static function booted(): void
    {
        static::saved(function (self $m) {
            app(SmartBinBroadcaster::class)->touched($m->smart_bin_id, 'report');
            app(LiveRecords::class)->touched('bin-reports', (int) $m->problem_report_id, [$m->user_id]);
        });
    }

    protected function casts(): array
    {
        return [
            'type' => BinProblemType::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'distance_m' => 'integer',
            'far_from_bin' => 'boolean',
        ];
    }

    public function problem(): BelongsTo
    {
        return $this->belongsTo(SmartBinProblemReport::class, 'problem_report_id');
    }

    public function smartBin(): BelongsTo
    {
        return $this->belongsTo(SmartBin::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
