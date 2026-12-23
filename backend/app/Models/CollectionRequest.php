<?php

namespace App\Models;

use App\Enums\CollectionRequestStatus;
use App\Enums\CollectionRequestType;
use App\Enums\TimeSlot;
use App\Models\Concerns\RecordsAudit;
use App\Services\Routing\RouteStopSync;
use Database\Factories\CollectionRequestFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A resident's pickup booking. request_code (e.g. CR-20261224-7KQ2XM) is generated.
 * STEP 10: requested_date + pickup_time_slot_id is the booked slot (counted against the
 * slot's capacity while the status holds a booking); notes are the special instructions.
 * Status, approval and scheduling fields change only through the collection services,
 * which write collection_status_histories.
 */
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
        'request_type',
        'waste_category_id',
        'waste_item_id',
        'waste_description',
        'estimated_quantity',
        'quantity_unit',
    ];

    protected $attributes = [
        'status' => 'pending',
        'request_type' => 'regular_household',
    ];

    protected function casts(): array
    {
        return [
            'requested_date' => 'date',
            'preferred_time' => TimeSlot::class,
            'status' => CollectionRequestStatus::class,
            'request_type' => CollectionRequestType::class,
            'estimated_quantity' => 'decimal:2',
            'approved_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reschedule_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CollectionRequest $request) {
            $request->request_code ??= static::newRequestCode();
        });
        // STEP 13: a cancelled, rejected or rescheduled pickup leaves its route.
        static::updated(function (CollectionRequest $request) {
            if ($request->wasChanged(['status', 'requested_date', 'pickup_time_slot_id'])) {
                app(RouteStopSync::class)->requestChanged($request);
            }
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

    public function category(): BelongsTo
    {
        return $this->belongsTo(WasteCategory::class, 'waste_category_id')->withTrashed();
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(WasteItem::class, 'waste_item_id')->withTrashed();
    }

    public function timeSlot(): BelongsTo
    {
        return $this->belongsTo(PickupTimeSlot::class, 'pickup_time_slot_id');
    }

    public function recurringSchedule(): BelongsTo
    {
        return $this->belongsTo(RecurringPickupSchedule::class, 'recurring_pickup_schedule_id');
    }

    public function wasteReport(): BelongsTo
    {
        return $this->belongsTo(WasteReport::class)->withTrashed();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by')->withTrashed();
    }

    /** The current (latest) collection run. */
    public function latestCollection(): HasOne
    {
        return $this->hasOne(Collection::class)->latestOfMany();
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(CollectionStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    public function missedPickupReports(): HasMany
    {
        return $this->hasMany(MissedPickupReport::class)->orderBy('id');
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
            CollectionRequestStatus::Approved->value,
            CollectionRequestStatus::Scheduled->value,
            CollectionRequestStatus::Assigned->value,
            CollectionRequestStatus::InProgress->value,
        ]);
    }

    /** Requests that count against their slot's capacity. @param Builder<CollectionRequest> $query */
    public function scopeHoldingSlot(Builder $query): void
    {
        $query->whereIn('status', CollectionRequestStatus::slotHoldingValues());
    }
}
