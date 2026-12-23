<?php

namespace App\Models;

use App\Models\Concerns\RecordsAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A bookable pickup window (STEP 10), e.g. Morning 08:00–10:00, with a capacity per date,
 * ISO operating days (1 = Monday … 7 = Sunday) and optional service districts.
 */
class PickupTimeSlot extends Model
{
    use RecordsAudit;

    protected $fillable = [
        'name',
        'start_time',
        'end_time',
        'capacity',
        'operating_days',
        'service_districts',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'operating_days' => 'array',
            'service_districts' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function collectionRequests(): HasMany
    {
        return $this->hasMany(CollectionRequest::class);
    }

    public function operatesOn(Carbon $date): bool
    {
        return in_array($date->isoWeekday(), array_map('intval', $this->operating_days ?? []), true);
    }

    /** NULL or an empty list serves every district. */
    public function serves(?string $district): bool
    {
        $districts = $this->service_districts ?? [];

        return $districts === [] || ($district !== null && in_array(mb_strtolower($district), array_map('mb_strtolower', $districts), true));
    }

    /** "08:00–10:00". */
    public function window(): string
    {
        return substr((string) $this->start_time, 0, 5).'–'.substr((string) $this->end_time, 0, 5);
    }

    /** When this slot ends on a date, in the service timezone. */
    public function endsAt(Carbon $date): Carbon
    {
        return Carbon::parse($date->toDateString().' '.$this->end_time, config('ecocycle.collection.timezone'));
    }

    public function startsAt(Carbon $date): Carbon
    {
        return Carbon::parse($date->toDateString().' '.$this->start_time, config('ecocycle.collection.timezone'));
    }

    /** @param Builder<PickupTimeSlot> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
