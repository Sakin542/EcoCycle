<?php

namespace App\Models;

use App\Enums\CollectionStatus;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\CollectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One physical collection run that fulfils a CollectionRequest.
 * (Named after the domain; unrelated to Laravel's Collection class.)
 */
class Collection extends Model
{
    /** @use HasFactory<CollectionFactory> */
    use HasFactory, RecordsAudit;

    protected $fillable = [
        'collection_request_id',
        'collector_id',
        'vehicle_id',
        'actual_collection_date',
        'actual_weight',
        'collection_status',
        'notes',
        'proof_image_path',
    ];

    protected function casts(): array
    {
        return [
            'actual_collection_date' => 'datetime',
            'actual_weight' => 'decimal:2',
            'collection_status' => CollectionStatus::class,
        ];
    }

    public function collectionRequest(): BelongsTo
    {
        return $this->belongsTo(CollectionRequest::class)->withTrashed();
    }

    public function collector(): BelongsTo
    {
        return $this->belongsTo(Collector::class)->withTrashed();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    /** Journey checkpoints, oldest first. */
    public function trackingEvents(): HasMany
    {
        return $this->hasMany(WasteTracking::class)->orderBy('recorded_at');
    }

    public function recyclingTransactions(): HasMany
    {
        return $this->hasMany(RecyclingTransaction::class);
    }

    public function rewards(): HasMany
    {
        return $this->hasMany(Reward::class);
    }

    public function wasteTransactions(): HasMany
    {
        return $this->hasMany(WasteTransaction::class);
    }

    /** @param Builder<Collection> $query */
    public function scopeStatus(Builder $query, CollectionStatus $status): void
    {
        $query->where('collection_status', $status->value);
    }
}
