<?php

namespace App\Models;

use App\Enums\GradeReason;
use App\Enums\MaterialGrade;
use App\Enums\WasteUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One material of a submission (STEP 18). estimated_* is what the resident entered (never a
 * final weight); received / accepted / rejected kg and the grade come from center staff.
 */
class RecyclingSubmissionItem extends Model
{
    protected $fillable = ['note'];

    protected function casts(): array
    {
        return [
            'estimated_quantity' => 'decimal:2',
            'estimated_unit' => WasteUnit::class,
            'received_weight_kg' => 'decimal:2',
            'accepted_weight_kg' => 'decimal:2',
            'rejected_weight_kg' => 'decimal:2',
            'grade' => MaterialGrade::class,
            'grade_reason' => GradeReason::class,
            'graded_at' => 'datetime',
            'added_by_center' => 'boolean',
            'ai_suggestion_shown' => 'boolean',
            'ai_shown_before_choice' => 'boolean',
            'ai_confidence' => 'decimal:4',
            'ai_agreed' => 'boolean',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(RecyclingSubmission::class, 'recycling_submission_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    public function originalCategory(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'original_waste_category_id')->withTrashed();
    }

    public function originalItem(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'original_waste_item_id')->withTrashed();
    }

    public function photos(): HasMany
    {
        return $this->hasMany(RecyclingItemPhoto::class)->orderBy('id');
    }

    public function grader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'graded_by')->withTrashed();
    }

    public function recyclingTransaction(): HasOne
    {
        return $this->hasOne(RecyclingTransaction::class);
    }

    public function wasteTransaction(): HasOne
    {
        return $this->hasOne(WasteTransaction::class);
    }
}
