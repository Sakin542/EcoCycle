<?php

namespace App\Models;

use App\Enums\WasteReportStatus;
use Database\Factories\WasteReportFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A resident's report of dumped or overflowing waste at a location. */
class WasteReport extends Model
{
    /** @use HasFactory<WasteReportFactory> */
    use HasFactory, SoftDeletes;

    /** user_id via $user->wasteReports(); status changes through moderation only. */
    protected $fillable = [
        'address_id',
        'waste_category_id',
        'title',
        'description',
        'image_path',
        'latitude',
        'longitude',
        'reported_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => WasteReportStatus::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'reported_at' => 'datetime',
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

    /** @param Builder<WasteReport> $query */
    public function scopeStatus(Builder $query, WasteReportStatus $status): void
    {
        $query->where('status', $status->value);
    }
}
