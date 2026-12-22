<?php

namespace App\Models;

use App\Enums\CollectionRequestStatus;
use App\Enums\TimeSlot;
use App\Models\Concerns\RecordsAudit;
use Database\Factories\CollectionRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/** A resident's pickup booking. request_code (e.g. CR-20261224-7KQ2XM) is generated. */
class CollectionRequest extends Model
{
    /** @use HasFactory<CollectionRequestFactory> */
    use HasFactory, RecordsAudit, SoftDeletes;

    /** user_id via $user->collectionRequests(); request_code and status are system-managed. */
    protected $fillable = [
        'address_id',
        'requested_date',
        'preferred_time',
        'notes',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected function casts(): array
    {
        return [
            'requested_date' => 'date',
            'preferred_time' => TimeSlot::class,
            'status' => CollectionRequestStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CollectionRequest $request) {
            $request->request_code ??= static::newRequestCode();
        });
    }

    public static function newRequestCode(): string
    {
        do {
            $code = 'CR-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
        } while (static::withTrashed()->where('request_code', $code)->exists());

        return $code;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(Address::class)->withTrashed();
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    public function complaints(): HasMany
    {
        return $this->hasMany(Complaint::class);
    }

    /** @param Builder<CollectionRequest> $query */
    public function scopeStatus(Builder $query, CollectionRequestStatus $status): void
    {
        $query->where('status', $status->value);
    }

    /** Requests still waiting to be collected. @param Builder<CollectionRequest> $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('status', [
            CollectionRequestStatus::Pending->value,
            CollectionRequestStatus::Scheduled->value,
            CollectionRequestStatus::Assigned->value,
            CollectionRequestStatus::InProgress->value,
        ]);
    }
}
