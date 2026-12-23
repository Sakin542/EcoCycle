<?php

namespace App\Models;

use App\Enums\WasteReportPriority;
use App\Enums\WasteReportStatus;
use App\Enums\WasteReportType;
use Database\Factories\WasteReportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A resident's report of a waste problem at a location (STEP 08).
 * Status, priority, assignee and reference number change only through
 * WasteReportService, which also writes the history tables.
 */
class WasteReport extends Model
{
    /** @use HasFactory<WasteReportFactory> */
    use HasFactory, SoftDeletes;

    /** user_id via $user->wasteReports(); workflow fields via WasteReportService. */
    protected $fillable = [
        'address_id',
        'waste_category_id',
        'title',
        'description',
        'report_type',
        'latitude',
        'longitude',
        'location_description',
        'observed_at',
        'is_anonymous_public',
        'reported_at',
    ];

    protected $attributes = [
        'status' => 'submitted',
        'priority' => 'medium',
        'report_type' => 'general',
        'is_anonymous_public' => false,
    ];

    protected function casts(): array
    {
        return [
            'status' => WasteReportStatus::class,
            'priority' => WasteReportPriority::class,
            'report_type' => WasteReportType::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'is_anonymous_public' => 'boolean',
            'reported_at' => 'datetime',
            'observed_at' => 'datetime',
            'assigned_at' => 'datetime',
            'verified_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function images(): HasMany
    {
        return $this->hasMany(WasteReportImage::class)->orderBy('id');
    }

    public function firstImage(): HasOne
    {
        return $this->hasOne(WasteReportImage::class)->oldestOfMany();
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(WasteReportStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    public function priorityHistory(): HasMany
    {
        return $this->hasMany(WasteReportPriorityHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /** The reporter may still edit, withdraw or change photos only before staff pick it up. */
    public function isEditableByReporter(): bool
    {
        return $this->status === WasteReportStatus::Submitted;
    }

    /** @param Builder<WasteReport> $query */
    public function scopeStatus(Builder $query, WasteReportStatus $status): void
    {
        $query->where('status', $status->value);
    }

    /** @param Builder<WasteReport> $query */
    public function scopeOfType(Builder $query, WasteReportType $type): void
    {
        $query->where('report_type', $type->value);
    }
}
