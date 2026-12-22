<?php

namespace App\Models;

use App\Enums\CleanupEventStatus;
use App\Enums\ParticipantStatus;
use Database\Factories\CleanupEventFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CleanupEvent extends Model
{
    /** @use HasFactory<CleanupEventFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'organization_id',
        'title',
        'description',
        'location',
        'latitude',
        'longitude',
        'event_date',
        'start_time',
        'end_time',
        'participant_limit',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'event_date' => 'date',
            'participant_limit' => 'integer',
            'status' => CleanupEventStatus::class,
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Registered users, through cleanup_event_participants. */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'cleanup_event_participants')
            ->withPivot(['status', 'registered_at'])
            ->withTimestamps();
    }

    /** Whether another participant can register. */
    public function hasCapacity(): bool
    {
        if ($this->participant_limit === null) {
            return true;
        }

        $taken = $this->participants()
            ->wherePivotIn('status', [ParticipantStatus::Registered->value, ParticipantStatus::Attended->value])
            ->count();

        return $taken < $this->participant_limit;
    }

    /** @param Builder<CleanupEvent> $query */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where('status', CleanupEventStatus::Published->value)
            ->whereDate('event_date', '>=', today());
    }
}
