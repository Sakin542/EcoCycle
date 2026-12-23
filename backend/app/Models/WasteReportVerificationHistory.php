<?php

namespace App\Models;

use App\Enums\ReportVerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One verification decision or evidence event on a waste report (STEP 09). Append-only:
 * written by WasteReportVerificationService, never updated or deleted.
 */
class WasteReportVerificationHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_id',
        'event',
        'old_verification_status',
        'new_verification_status',
        'decision_reason',
        'internal_notes',
    ];

    protected function casts(): array
    {
        return [
            'old_verification_status' => ReportVerificationStatus::class,
            'new_verification_status' => ReportVerificationStatus::class,
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Verification history is append-only.'));
        static::deleting(fn () => throw new LogicException('Verification history cannot be deleted.'));
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class, 'waste_report_id')->withTrashed();
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id')->withTrashed();
    }
}
