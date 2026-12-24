<?php

namespace App\Models;

use App\Enums\MaterialGrade;
use App\Enums\ProcessingStatus;
use App\Enums\RecyclingSource;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\RecyclingTransactionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Waste received by a recycling centre, and how much was recycled or rejected. STEP 17: from an
 * EcoCycle pickup (collection_id, UNIQUE) or another source; status steps, weights and history
 * (recycling_processing_logs) are handled by RecyclingRecordService. Never deleted.
 */
class RecyclingTransaction extends Model
{
    /** @use HasFactory<RecyclingTransactionFactory> */
    use HasFactory, RecordsAudit;

    protected $fillable = [
        'recycling_center_id',
        'collection_id',
        'waste_category_id',
        'received_weight',
        'recycled_weight',
        'rejected_weight',
        'processing_status',
        'transaction_date',
        'supplier_note',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'received_weight' => 'decimal:2',
            'recycled_weight' => 'decimal:2',
            'rejected_weight' => 'decimal:2',
            'processing_status' => ProcessingStatus::class,
            'transaction_date' => 'datetime',
            'source' => RecyclingSource::class,
            'completed_at' => 'datetime',
            'grade' => MaterialGrade::class,
            'corrected_at' => 'datetime',
        ];
    }

    public function recyclingCenter(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class)->withTrashed();
    }

    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    /** STEP 18: the submitted material this record belongs to (one record per item). */
    public function submissionItem(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmissionItem::class, 'recycling_submission_item_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(RecyclingProcessingLog::class)->orderBy('id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by')->withTrashed();
    }

    /** Recycled share of what was received, 0-100. */
    public function recoveryRate(): float
    {
        return (float) $this->received_weight > 0
            ? round((float) $this->recycled_weight / (float) $this->received_weight * 100, 1)
            : 0.0;
    }

    /** @param Builder<RecyclingTransaction> $query */
    public function scopeBetween(Builder $query, \DateTimeInterface $from, \DateTimeInterface $to): void
    {
        $query->whereBetween('transaction_date', [$from, $to]);
    }
}
