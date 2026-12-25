<?php

namespace App\Models;

use App\Enums\MaterialPriceStatus;
use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * STEP 19: one BDT-per-kg price for a material and grade, valid from starts_on until ends_on (or
 * until the next price starts). Nothing is mass assignable: prices change only through
 * MaterialPriceService. A price that paid a deposit can never change its amount, scope or start.
 */
class MaterialPrice extends Model
{
    use RecordsAudit;

    protected $fillable = [];

    /** These define what a deposit was paid with; frozen once the price was used. */
    public const FROZEN_WHEN_USED = ['waste_category_id', 'waste_item_id', 'recycling_center_id', 'grade', 'price_per_kg', 'starts_on'];

    protected function casts(): array
    {
        return [
            'price_per_kg' => 'decimal:2',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'status' => MaterialPriceStatus::class,
            'approved_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (MaterialPrice $p) {
            if ($p->isDirty(self::FROZEN_WHEN_USED) && $p->wasUsed()) {
                throw new LogicException('A price that paid a deposit cannot be changed.');
            }
        });
        static::deleting(function (MaterialPrice $p) {
            if ($p->wasUsed()) {
                throw new LogicException('A price that paid a deposit cannot be deleted.');
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    public function center(): BelongsTo
    {
        return $this->belongsTo(RecyclingCenter::class, 'recycling_center_id')->withTrashed();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    public function depositItems(): HasMany
    {
        return $this->hasMany(WasteBankDepositItem::class);
    }

    public function wasUsed(): bool
    {
        return $this->exists && WasteBankDepositItem::query()->where('material_price_id', $this->id)->exists();
    }

    /** Same category, item, center and grade (the "scope" two active prices may not share in time). @param Builder<MaterialPrice> $q */
    public function scopeSameScope(Builder $q, int $categoryId, ?int $itemId, ?int $centerId, string $grade): void
    {
        $q->where('waste_category_id', $categoryId)->where('grade', $grade)
            ->when($itemId, fn ($q) => $q->where('waste_item_id', $itemId), fn ($q) => $q->whereNull('waste_item_id'))
            ->when($centerId, fn ($q) => $q->where('recycling_center_id', $centerId), fn ($q) => $q->whereNull('recycling_center_id'));
    }

    /** Active and valid on the given Y-m-d date. @param Builder<MaterialPrice> $q */
    public function scopeValidOn(Builder $q, string $date): void
    {
        $q->where('status', MaterialPriceStatus::Active->value)->whereDate('starts_on', '<=', $date)
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $date));
    }
}
