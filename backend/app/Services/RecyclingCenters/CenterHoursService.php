<?php

namespace App\Services\RecyclingCenters;

use App\Enums\CenterOperatingStatus;
use App\Models\RecyclingCenter;
use App\Models\RecyclingCenterHour;
use App\Models\RecyclingCenterSpecialHour;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opening hours and "open now" (STEP 17), always in Asia/Dhaka and never stored.
 *
 * Order: operating status (temporarily closed, full, permanently closed) → a special date →
 * the weekly hours. A period may close after midnight (closes earlier than it opens); periods
 * of one week may not overlap. No hours at all = "Hours not available", never "Closed".
 */
class CenterHoursService
{
    private function tz(): string
    {
        return (string) config('ecocycle.recycling_centers.timezone');
    }

    /**
     * @return array{state: string, is_open: ?bool, label: string, reason: ?string, closes_at: ?string, next_open_at: ?string}
     */
    public function openNow(RecyclingCenter $center, ?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy()->setTimezone($this->tz());
        $weekly = $center->relationLoaded('hours') ? $center->hours : $center->hours()->get();
        $special = ($center->relationLoaded('specialHours') ? $center->specialHours : $center->specialHours()->get())
            ->keyBy(fn ($s) => $s->date->toDateString());

        $result = fn (string $state, ?bool $open, string $label, ?string $reason = null, ?Carbon $closes = null, ?Carbon $next = null) => [
            'state' => $state, 'is_open' => $open, 'label' => $label, 'reason' => $reason,
            'closes_at' => $closes?->toIso8601String(), 'next_open_at' => $next?->toIso8601String(),
        ];

        $status = $center->operating_status ?? CenterOperatingStatus::Open;
        if ($status === CenterOperatingStatus::PermanentlyClosed) {
            return $result('closed', false, 'Permanently closed', $center->status_note);
        }
        if ($weekly->isEmpty() && $special->isEmpty()) {
            return $status === CenterOperatingStatus::Open
                ? $result('unknown', null, 'Hours not available')
                : $result('closed', false, $status->label(), $center->status_note);
        }
        if ($status !== CenterOperatingStatus::Open) {
            $from = $status === CenterOperatingStatus::TemporarilyClosed && $center->reopens_on
                ? Carbon::parse($center->reopens_on->toDateString(), $this->tz())->startOfDay() : null;
            $next = $from ? $this->nextOpening($weekly, $special, $from->lt($at) ? $at : $from) : null;

            return $result('closed', false, $status->label(), $center->status_note, null, $next);
        }

        foreach ([$at->copy()->subDay(), $at->copy()] as $day) {
            foreach ($this->periods($day, $weekly, $special) as [$start, $end]) {
                if ($at->gte($start) && $at->lt($end)) {
                    return $result('open', true, 'Open now · closes '.$end->format('g:i A'), null, $end);
                }
            }
        }
        $todaySpecial = $special->get($at->toDateString());
        $next = $this->nextOpening($weekly, $special, $at);

        return $result('closed', false, $todaySpecial?->is_closed ? 'Closed today' : 'Closed now', $todaySpecial?->reason, null, $next);
    }

    /**
     * The week for display: each ISO weekday with its periods, today marked.
     *
     * @return list<array{weekday: int, name: string, today: bool, periods: list<array{opens_at: string, closes_at: string, overnight: bool}>}>
     */
    public function week(RecyclingCenter $center, ?Carbon $at = null): array
    {
        $at = ($at ?? now())->copy()->setTimezone($this->tz());
        $weekly = $center->relationLoaded('hours') ? $center->hours : $center->hours()->get();
        $names = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $out = [];
        foreach ($names as $day => $name) {
            $out[] = [
                'weekday' => $day,
                'name' => $name,
                'today' => $at->isoWeekday() === $day,
                'periods' => $weekly->where('weekday', $day)->sortBy('opens_at')->values()->map(fn ($h) => [
                    'opens_at' => substr($h->opens_at, 0, 5), 'closes_at' => substr($h->closes_at, 0, 5), 'overnight' => $h->closes_at <= $h->opens_at,
                ])->all(),
            ];
        }

        return $out;
    }

    /**
     * Replaces the weekly hours. Each period: weekday 1-7, opens_at and closes_at "HH:MM".
     *
     * @param  list<array{weekday: int, opens_at: string, closes_at: string}>  $periods
     */
    public function setWeekly(RecyclingCenter $center, array $periods): void
    {
        $clean = [];
        foreach (array_values($periods) as $i => $p) {
            [$open, $close] = [substr((string) $p['opens_at'], 0, 5), substr((string) $p['closes_at'], 0, 5)];
            if ($open === $close) {
                throw ValidationException::withMessages(["periods.{$i}.closes_at" => 'A period must close at another time than it opens.']);
            }
            $clean[] = ['weekday' => (int) $p['weekday'], 'opens_at' => $open, 'closes_at' => $close];
        }
        if ($pair = $this->overlap($clean)) {
            [$a, $b] = $pair;
            $names = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
            throw ValidationException::withMessages(["periods.{$b}" => "{$names[$clean[$b]['weekday']]} {$clean[$b]['opens_at']}–{$clean[$b]['closes_at']} overlaps {$names[$clean[$a]['weekday']]} {$clean[$a]['opens_at']}–{$clean[$a]['closes_at']}."]);
        }
        DB::transaction(function () use ($center, $clean) {
            $center->hours()->delete();
            foreach ($clean as $p) {
                $h = new RecyclingCenterHour($p);
                $h->forceFill(['recycling_center_id' => $center->id])->save();
            }
        });
    }

    /** @param array{date: string, is_closed: bool, opens_at?: ?string, closes_at?: ?string, reason?: ?string} $data */
    public function setSpecial(RecyclingCenter $center, array $data): RecyclingCenterSpecialHour
    {
        $closed = (bool) $data['is_closed'];
        if (! $closed && (empty($data['opens_at']) || empty($data['closes_at']) || substr($data['opens_at'], 0, 5) === substr($data['closes_at'], 0, 5))) {
            throw ValidationException::withMessages(['opens_at' => 'Give the special opening and closing times, or mark the date as closed.']);
        }
        $row = RecyclingCenterSpecialHour::query()->firstOrNew(['recycling_center_id' => $center->id, 'date' => Carbon::parse($data['date'])->toDateString()]);
        $row->forceFill([
            'recycling_center_id' => $center->id,
            'is_closed' => $closed,
            'opens_at' => $closed ? null : substr($data['opens_at'], 0, 5),
            'closes_at' => $closed ? null : substr($data['closes_at'], 0, 5),
            'reason' => $data['reason'] ?? null,
        ])->save();

        return $row;
    }

    // ---------------------------------------------------------------- helpers

    /** The open periods that START on $day. @return list<array{0: Carbon, 1: Carbon}> */
    /**
     * STEP 18: the periods a center is open on one date (special date first, then weekly hours),
     * ignoring the operating status. Empty = closed that day.
     *
     * @return list<array{0: Carbon, 1: Carbon}>
     */
    public function periodsOn(RecyclingCenter $center, Carbon|string $date): array
    {
        $day = Carbon::parse($date instanceof Carbon ? $date->toDateString() : $date, $this->tz())->startOfDay();
        $weekly = $center->relationLoaded('hours') ? $center->hours : $center->hours()->get();
        $special = ($center->relationLoaded('specialHours') ? $center->specialHours : $center->specialHours()->get())
            ->keyBy(fn ($s) => $s->date->toDateString());

        return $this->periods($day, $weekly, $special);
    }

    private function periods(Carbon $day, Collection $weekly, Collection $special): array
    {
        $date = $day->toDateString();
        $rows = ($s = $special->get($date))
            ? ($s->is_closed ? [] : [[$s->opens_at, $s->closes_at]])
            : $weekly->where('weekday', $day->isoWeekday())->map(fn ($h) => [$h->opens_at, $h->closes_at])->all();
        $out = [];
        foreach ($rows as [$open, $close]) {
            $start = Carbon::parse("{$date} ".substr($open, 0, 5), $this->tz());
            $end = Carbon::parse("{$date} ".substr($close, 0, 5), $this->tz());
            if ($end->lte($start)) {
                $end->addDay(); // closes after midnight
            }
            $out[] = [$start, $end];
        }

        return $out;
    }

    private function nextOpening(Collection $weekly, Collection $special, Carbon $after): ?Carbon
    {
        for ($i = 0; $i <= 14; $i++) {
            $day = $after->copy()->startOfDay()->addDays($i);
            $starts = collect($this->periods($day, $weekly, $special))->map(fn ($p) => $p[0])->filter(fn ($s) => $s->gt($after))->sort()->values();
            if ($starts->isNotEmpty()) {
                return $starts->first();
            }
        }

        return null;
    }

    /** The first two periods that overlap (minutes of the week, wrapping Sunday → Monday). @return array{0: int, 1: int}|null */
    private function overlap(array $periods): ?array
    {
        $week = 7 * 1440;
        $spans = [];
        foreach ($periods as $i => $p) {
            [$oh, $om] = array_map('intval', explode(':', $p['opens_at']));
            [$ch, $cm] = array_map('intval', explode(':', $p['closes_at']));
            $open = $oh * 60 + $om;
            $close = $ch * 60 + $cm;
            $start = ($p['weekday'] - 1) * 1440 + $open;
            $spans[$i] = [$start, $start + ($close > $open ? $close - $open : 1440 - $open + $close)];
        }
        foreach ($spans as $a => [$s1, $e1]) {
            foreach ($spans as $b => [$s2, $e2]) {
                if ($b <= $a) {
                    continue;
                }
                foreach ([0, $week, -$week] as $shift) {
                    if ($s1 < $e2 + $shift && $s2 + $shift < $e1) {
                        return [$a, $b];
                    }
                }
            }
        }

        return null;
    }
}
