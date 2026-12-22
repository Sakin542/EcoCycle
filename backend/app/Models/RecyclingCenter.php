<?php

namespace App\Models;

use App\Enums\RecordStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\RecyclingCenterFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class RecyclingCenter extends Model
{
    /** @use HasFactory<RecyclingCenterFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** manager_id and status are set by administrators. */
    protected $fillable = [
        'name',
        'registration_number',
        'address_id',
        'contact_person',
        'phone',
        'email',
        'latitude',
        'longitude',
        'processing_capacity',
    ];

    protected function casts(): array
    {
        return [
            'status' => RecordStatus::class,
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'processing_capacity' => 'decimal:2',
        ];
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class);
    }

    /** The Recycling Center Manager responsible for this centre. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function recyclingTransactions(): HasMany
    {
        return $this->hasMany(RecyclingTransaction::class);
    }

    /** @param Builder<RecyclingCenter> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', RecordStatus::Active->value);
    }
}
