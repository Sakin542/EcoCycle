<?php

namespace App\Models;

use App\Enums\WasteUnit;
use Database\Factories\WasteCategoryFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WasteCategory extends Model
{
    /** @use HasFactory<WasteCategoryFactory> */
    use HasFactory, SoftDeletes;

    /** @var list<string> */
    protected $fillable = [
        'name',
        'slug',
        'description',
        'unit',
        'is_recyclable',
        'points_per_unit',
        'is_active',
        'sort_order',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'unit' => WasteUnit::class,
            'is_recyclable' => 'boolean',
            'points_per_unit' => 'decimal:2',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** @param Builder<WasteCategory> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
