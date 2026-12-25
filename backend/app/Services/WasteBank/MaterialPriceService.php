<?php

namespace App\Services\WasteBank;

use App\Enums\MaterialGrade;
use App\Enums\MaterialPriceStatus;
use App\Events\MaterialPriceActivated;
use App\Exceptions\ApiException;
use App\Exceptions\ConfirmationRequiredException;
use App\Models\AuditLog;
use App\Models\MaterialPrice;
use App\Models\RecyclingCenter;
use App\Models\User;
use App\Models\WasteBankDepositItem;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * STEP 19 Part A: the daily material price list.
 *
 * - A price runs from starts_on until the next price of the same scope starts; adding a price
 *   closes the previous one the day before. Scope = category + item (or every item) + center (or
 *   every center) + grade. Two active prices of one scope never overlap: checked here, inside a
 *   transaction that locks the category row (MySQL unique keys cannot do it, NULLs repeat).
 * - A price that paid a deposit is never changed. A future, never-used price can be cancelled.
 * - Choosing a price: item at this center, item at all centers, category at this center,
 *   category at all centers. waste_items.estimated_price is never used to pay.
 */
class MaterialPriceService
{
    public function timezone(): string
    {
        return (string) config('ecocycle.waste_bank.timezone', 'Asia/Dhaka');
    }

    public function today(): string
    {
        return CarbonImmutable::now($this->timezone())->toDateString();
    }

    /** The price that pays `grade` of this material at this center on `date` (Y-m-d), or null. */
    public function resolve(int $categoryId, ?int $itemId, ?int $centerId, string $grade, string $date): ?MaterialPrice
    {
        if (! in_array($grade, MaterialGrade::suggestable(), true)) {
            return null; // rejected material has no price
        }

        return MaterialPrice::query()->validOn($date)
            ->where('waste_category_id', $categoryId)->where('grade', $grade)
            ->where(fn ($q) => $itemId ? $q->whereNull('waste_item_id')->orWhere('waste_item_id', $itemId) : $q->whereNull('waste_item_id'))
            ->where(fn ($q) => $centerId ? $q->whereNull('recycling_center_id')->orWhere('recycling_center_id', $centerId) : $q->whereNull('recycling_center_id'))
            // item before category, then this center before all centers
            ->orderByRaw('waste_item_id IS NULL, recycling_center_id IS NULL')
            ->first();
    }

    /**
     * Admin: a new active price. `$confirm` acknowledges the >50 % change warning.
     *
     * @param  array<string, mixed>  $data  waste_category_id, waste_item_id?, recycling_center_id?, grade, price_per_kg, starts_on, note?
     */
    public function create(User $admin, array $data, bool $confirm = false, string $source = 'manual'): MaterialPrice
    {
        $clean = $this->clean($data);

        $price = DB::transaction(function () use ($admin, $clean, $confirm, $source) {
            $this->lockCategory($clean['waste_category_id']);
            $this->assertCanActivate($clean, null, $confirm);
            $price = new MaterialPrice;
            $price->forceFill($clean + [
                'status' => MaterialPriceStatus::Active, 'source' => $source,
                'created_by' => $admin->id, 'approved_by' => $admin->id, 'approved_at' => now(),
            ])->save();
            $this->closePrevious($price);

            return $price;
        });
        MaterialPriceActivated::dispatch($price->id);

        return $price->refresh();
    }

    /**
     * Manager: suggest a price for their own center; an admin approves or rejects it.
     *
     * @param  array<string, mixed>  $data
     */
    public function suggest(User $manager, RecyclingCenter $center, array $data): MaterialPrice
    {
        $clean = $this->clean(['recycling_center_id' => $center->id] + $data);
        $price = new MaterialPrice;
        $price->forceFill($clean + ['status' => MaterialPriceStatus::Suggested, 'source' => 'suggestion', 'created_by' => $manager->id])->save();

        return $price;
    }

    /** Admin: change a suggestion or draft before approving it (only while it waits). @param array<string, mixed> $data */
    public function updateSuggestion(MaterialPrice $price, array $data): MaterialPrice
    {
        if ($price->status !== MaterialPriceStatus::Suggested) {
            throw new ApiException('Only a price that waits for approval can be changed. Add a new price instead.', 409);
        }
        $clean = $this->clean([
            'waste_category_id' => $price->waste_category_id, 'waste_item_id' => $price->waste_item_id,
            'recycling_center_id' => $price->recycling_center_id, 'grade' => $data['grade'] ?? $price->grade,
            'price_per_kg' => $data['price_per_kg'] ?? $price->price_per_kg, 'starts_on' => $data['starts_on'] ?? $price->starts_on->toDateString(),
            'note' => array_key_exists('note', $data) ? $data['note'] : $price->note,
        ]);
        $price->forceFill($clean)->save();

        return $price;
    }

    public function approve(User $admin, MaterialPrice $price, bool $confirm = false): MaterialPrice
    {
        DB::transaction(function () use ($admin, $price, $confirm) {
            $this->lockCategory((int) $price->waste_category_id);
            $p = MaterialPrice::query()->lockForUpdate()->findOrFail($price->id);
            if ($p->status !== MaterialPriceStatus::Suggested) {
                throw new ApiException('This price is not waiting for approval.', 409);
            }
            $this->assertCanActivate($this->scopeOf($p), $p->id, $confirm);
            $p->forceFill(['status' => MaterialPriceStatus::Active, 'approved_by' => $admin->id, 'approved_at' => now()])->save();
            $this->closePrevious($p);
        });
        MaterialPriceActivated::dispatch($price->id);

        return $price->refresh();
    }

    public function reject(User $admin, MaterialPrice $price, string $reason): MaterialPrice
    {
        return DB::transaction(function () use ($admin, $price, $reason) {
            $p = MaterialPrice::query()->lockForUpdate()->findOrFail($price->id);
            if ($p->status !== MaterialPriceStatus::Suggested) {
                throw new ApiException('This price is not waiting for approval.', 409);
            }
            $p->forceFill(['status' => MaterialPriceStatus::Rejected, 'decided_by' => $admin->id, 'decided_at' => now(), 'note' => mb_substr($reason, 0, 255)])->save();

            return $p;
        });
    }

    /** Admin: cancel a future price that never paid anything. The previous price runs on again. */
    public function cancel(User $admin, MaterialPrice $price, string $reason): MaterialPrice
    {
        return DB::transaction(function () use ($admin, $price, $reason) {
            $this->lockCategory((int) $price->waste_category_id);
            $p = MaterialPrice::query()->lockForUpdate()->findOrFail($price->id);
            if ($p->status !== MaterialPriceStatus::Active) {
                throw new ApiException('Only an active price can be cancelled.', 409);
            }
            if ($p->starts_on->toDateString() <= $this->today()) {
                throw new ApiException('This price has already started. Add a new price to change it.', 409);
            }
            if ($p->wasUsed()) {
                throw new ApiException('This price already paid a deposit, so it cannot be cancelled.', 409);
            }
            $previous = MaterialPrice::query()->sameScope(...$this->scopeArgs($p))->where('status', MaterialPriceStatus::Active->value)
                ->whereKeyNot($p->id)->whereDate('ends_on', $p->starts_on->copy()->subDay()->toDateString())->lockForUpdate()->first();
            $previous?->forceFill(['ends_on' => $p->ends_on])->save();
            $p->forceFill(['status' => MaterialPriceStatus::Cancelled, 'decided_by' => $admin->id, 'decided_at' => now(),
                'note' => mb_substr(trim(($p->note ? $p->note.' · ' : '').'Cancelled: '.$reason), 0, 255)])->save();

            return $p;
        });
    }

    /**
     * Admin, once: draft prices (waiting for approval) from the waste guide's indicative
     * estimated_price, for active kg items. The same value is offered for A, B and C: change them
     * before approving. Items that already have a price or a draft are skipped.
     *
     * @return array{created: int, skipped: int}
     */
    public function draftsFromEstimates(User $admin): array
    {
        $created = 0;
        $skipped = 0;
        $start = $this->today();
        $items = WasteItem::query()->where('status', 'active')->where('unit', 'kg')->where('estimated_price', '>', 0)
            ->whereHas('category', fn ($q) => $q->where('status', 'active'))->orderBy('id')->get();
        foreach ($items as $item) {
            foreach (MaterialGrade::suggestable() as $grade) {
                $exists = MaterialPrice::query()->sameScope((int) $item->waste_category_id, $item->id, null, $grade)
                    ->whereIn('status', [MaterialPriceStatus::Active->value, MaterialPriceStatus::Suggested->value])->exists();
                if ($exists) {
                    $skipped++;

                    continue;
                }
                $p = new MaterialPrice;
                $p->forceFill([
                    'waste_category_id' => $item->waste_category_id, 'waste_item_id' => $item->id, 'recycling_center_id' => null,
                    'grade' => $grade, 'price_per_kg' => Money::parse((string) $item->estimated_price), 'starts_on' => $start,
                    'status' => MaterialPriceStatus::Suggested, 'source' => 'estimate', 'created_by' => $admin->id,
                    'note' => 'Draft from the waste guide estimate. Check it before approving.',
                ])->save();
                $created++;
            }
        }

        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Admin CSV import. Columns: category, item, center_id, grade, price_per_kg, starts_on, note.
     * `$commit` false = preview only. Either every line is saved, or none.
     *
     * @return array{lines: list<array<string, mixed>>, errors: array<int, list<string>>, warnings: array<int, string>, saved: int}
     */
    public function import(User $admin, string $csv, bool $commit, bool $confirm = false): array
    {
        [$lines, $errors] = $this->parseCsv($csv);
        $warnings = [];
        foreach ($lines as $n => $line) {
            try {
                $this->assertCanActivate($line, null, true);
                if ($w = $this->changeWarning($line)) {
                    $warnings[$n] = $w['message'];
                }
            } catch (ConfirmationRequiredException|ApiException $e) {
                $errors[$n][] = $e->getMessage();
            }
        }
        $preview = collect($lines)->map(fn ($l, $n) => ['line' => $n] + $l + ['ok' => empty($errors[$n])])->values()->all();
        ksort($errors);
        $result = ['lines' => $preview, 'errors' => $errors, 'warnings' => $warnings, 'saved' => 0];
        if (! $commit || $errors || ! $lines) {
            return $result;
        }
        if ($warnings && ! $confirm) {
            throw new ConfirmationRequiredException('Some prices change by more than '.config('ecocycle.waste_bank.price_change_warn_percent').' %. Check them and confirm.', ['warnings' => $warnings]);
        }
        $ids = [];
        try {
            DB::transaction(function () use ($admin, $lines, &$ids) {
                foreach ($lines as $n => $line) {
                    try {
                        $ids[] = $this->createInTransaction($admin, $line, 'csv');
                    } catch (ApiException $e) {
                        throw ValidationException::withMessages(["line_{$n}" => "Line {$n}: ".$e->getMessage()]);
                    }
                }
            });
        } catch (ValidationException $e) {
            return ['saved' => 0, 'errors' => collect($e->errors())->mapWithKeys(fn ($m, $k) => [(int) substr($k, 5) => $m])->all()] + $result;
        }
        foreach ($ids as $id) {
            MaterialPriceActivated::dispatch($id);
        }
        AuditLog::record('material_prices_imported', MaterialPrice::query()->findOrFail($ids[0]), null, ['lines' => count($ids), 'ids' => $ids], $admin);

        return ['saved' => count($ids)] + $result;
    }

    /**
     * Today's prices: every active price valid today (by material and grade), with the date it
     * started, yesterday's price of the same scope and the direction of the change.
     *
     * @return list<array<string, mixed>>
     */
    public function todayList(?int $categoryId = null, ?int $centerId = null, ?string $date = null): array
    {
        $date ??= $this->today();
        $yesterday = CarbonImmutable::parse($date)->subDay()->toDateString();
        $rows = MaterialPrice::query()->validOn($date)->with(['category:id,name,slug', 'item:id,name,slug', 'center:id,name'])
            ->when($categoryId, fn ($q) => $q->where('waste_category_id', $categoryId))
            ->when($centerId, fn ($q) => $q->where(fn ($q) => $q->whereNull('recycling_center_id')->orWhere('recycling_center_id', $centerId)))
            ->orderBy('waste_category_id')->orderByRaw('waste_item_id IS NOT NULL, waste_item_id')->orderByRaw('recycling_center_id IS NOT NULL, recycling_center_id')->orderBy('grade')
            ->get();

        return $rows->map(function (MaterialPrice $p) use ($yesterday) {
            $before = MaterialPrice::query()->sameScope(...$this->scopeArgs($p))->validOn($yesterday)->value('price_per_kg');
            $trend = $before === null ? 'new' : match (Money::cmp((string) $p->price_per_kg, (string) $before)) {
                1 => 'up', -1 => 'down', default => 'same',
            };

            return $this->present($p) + ['yesterday_price' => $before !== null ? (string) $before : null, 'trend' => $trend, 'last_change' => $p->starts_on->toDateString()];
        })->all();
    }

    /**
     * Daily price per grade for one material over the last `$days` days (for the chart), using
     * the same choice order a deposit uses.
     *
     * @return array{days: list<array<string, mixed>>}
     */
    public function history(int $categoryId, ?int $itemId, ?int $centerId, int $days = 30): array
    {
        $end = CarbonImmutable::parse($this->today());
        $start = $end->subDays($days - 1);
        $prices = MaterialPrice::query()->where('status', MaterialPriceStatus::Active->value)->where('waste_category_id', $categoryId)
            ->where(fn ($q) => $itemId ? $q->whereNull('waste_item_id')->orWhere('waste_item_id', $itemId) : $q->whereNull('waste_item_id'))
            ->where(fn ($q) => $centerId ? $q->whereNull('recycling_center_id')->orWhere('recycling_center_id', $centerId) : $q->whereNull('recycling_center_id'))
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $start->toDateString()))
            ->get();
        $out = [];
        for ($d = $start; $d <= $end; $d = $d->addDay()) {
            $day = $d->toDateString();
            $row = ['date' => $day];
            foreach (MaterialGrade::suggestable() as $grade) {
                $best = $prices->filter(fn (MaterialPrice $p) => $p->grade === $grade && $p->starts_on->toDateString() <= $day && (! $p->ends_on || $p->ends_on->toDateString() >= $day))
                    ->sortBy(fn (MaterialPrice $p) => ($p->waste_item_id ? 0 : 2) + ($p->recycling_center_id ? 0 : 1))->first();
                $row[$grade] = $best ? (string) $best->price_per_kg : null;
            }
            $out[] = $row;
        }

        return ['days' => $out];
    }

    /**
     * The price calculator: today's price x kg. Always an estimate.
     *
     * @return array<string, mixed>
     */
    public function estimate(int $categoryId, ?int $itemId, ?int $centerId, string $grade, string $kg): array
    {
        $kg = Money::parse($kg, 2, false, 6);
        $price = $this->resolve($categoryId, $itemId, $centerId, $grade, $this->today());

        return [
            'grade' => $grade,
            'weight_kg' => $kg,
            'price_per_kg' => $price ? (string) $price->price_per_kg : null,
            'value' => $price ? Money::lineValue($kg, (string) $price->price_per_kg) : null,
            'price' => $price ? $this->present($price) : null,
            'currency' => config('ecocycle.waste_bank.currency'),
            'note' => 'Estimate. The final value depends on weight and grade at the center.',
        ];
    }

    /** @return array<string, mixed> */
    public function present(MaterialPrice $p): array
    {
        return [
            'id' => $p->id,
            'category' => $p->category ? ['id' => $p->category->id, 'name' => $p->category->name, 'slug' => $p->category->slug] : null,
            'item' => $p->item ? ['id' => $p->item->id, 'name' => $p->item->name, 'slug' => $p->item->slug] : null,
            'center' => $p->center ? ['id' => $p->center->id, 'name' => $p->center->name] : null,
            'grade' => $p->grade,
            'price_per_kg' => (string) $p->price_per_kg,
            'starts_on' => $p->starts_on?->toDateString(),
            'ends_on' => $p->ends_on?->toDateString(),
            'status' => $p->status?->value,
            'status_label' => $p->status?->label(),
            'status_icon' => $p->status?->icon(),
            'source' => $p->source,
            'is_sample' => $p->source === 'sample',
            'note' => $p->note,
        ];
    }

    // ---------------------------------------------------------------------------------------

    /** For the import, inside its transaction. @param array<string, mixed> $clean */
    private function createInTransaction(User $admin, array $clean, string $source): int
    {
        $this->lockCategory($clean['waste_category_id']);
        $this->assertCanActivate($clean, null, true);
        $p = new MaterialPrice;
        $p->forceFill($clean + ['status' => MaterialPriceStatus::Active, 'source' => $source, 'created_by' => $admin->id, 'approved_by' => $admin->id, 'approved_at' => now()])->save();
        $this->closePrevious($p);

        return $p->id;
    }

    /**
     * Rules before a price becomes active in its scope:
     * - no active price of the scope starts on or after this one (cancel that first);
     * - the price it closes was not used on or after the new start date;
     * - a change of more than 50 % needs `$confirm`.
     *
     * @param  array<string, mixed>  $s
     */
    private function assertCanActivate(array $s, ?int $ignoreId, bool $confirm): void
    {
        $scope = [$s['waste_category_id'], $s['waste_item_id'], $s['recycling_center_id'], $s['grade']];
        $later = MaterialPrice::query()->sameScope(...$scope)->where('status', MaterialPriceStatus::Active->value)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->whereDate('starts_on', '>=', $s['starts_on'])->orderBy('starts_on')->first();
        if ($later) {
            throw new ApiException("A price for this material and grade already starts on {$later->starts_on->toDateString()}. Cancel it first, or start after that date.", 422);
        }
        $previous = MaterialPrice::query()->sameScope(...$scope)->where('status', MaterialPriceStatus::Active->value)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))->whereDate('starts_on', '<', $s['starts_on'])
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $s['starts_on']))->first();
        if ($previous && WasteBankDepositItem::query()->where('material_price_id', $previous->id)
            ->whereHas('deposit', fn ($q) => $q->whereDate('received_on', '>=', $s['starts_on']))->exists()) {
            throw new ApiException("The current price already paid deposits on or after {$s['starts_on']}. Start the new price after the last paid day.", 422);
        }
        if (! $confirm && ($w = $this->changeWarning($s))) {
            throw new ConfirmationRequiredException($w['message'], $w);
        }
    }

    /** @param array<string, mixed> $s @return array<string, mixed>|null */
    private function changeWarning(array $s): ?array
    {
        $day = CarbonImmutable::parse($s['starts_on'])->subDay()->toDateString();
        $old = MaterialPrice::query()->sameScope($s['waste_category_id'], $s['waste_item_id'], $s['recycling_center_id'], $s['grade'])->validOn($day)->value('price_per_kg')
            ?? MaterialPrice::query()->sameScope($s['waste_category_id'], $s['waste_item_id'], $s['recycling_center_id'], $s['grade'])
                ->where('status', MaterialPriceStatus::Active->value)->whereDate('starts_on', '<', $s['starts_on'])->orderByDesc('starts_on')->value('price_per_kg');
        $change = Money::changePercent($old !== null ? (string) $old : null, $s['price_per_kg']);
        $limit = (string) config('ecocycle.waste_bank.price_change_warn_percent', 50);
        if ($change === null || bccomp(Money::abs($change), $limit, 2) <= 0) {
            return null;
        }

        return ['message' => "The new price {$s['price_per_kg']} BDT/kg is {$change} % different from the old price {$old} BDT/kg. Confirm to save it.",
            'old_price' => (string) $old, 'new_price' => $s['price_per_kg'], 'change_percent' => $change];
    }

    private function closePrevious(MaterialPrice $p): void
    {
        $dayBefore = $p->starts_on->copy()->subDay()->toDateString();
        MaterialPrice::query()->sameScope(...$this->scopeArgs($p))->where('status', MaterialPriceStatus::Active->value)->whereKeyNot($p->id)
            ->whereDate('starts_on', '<', $p->starts_on->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $p->starts_on->toDateString()))
            ->lockForUpdate()->get()
            ->each(fn (MaterialPrice $old) => $old->forceFill(['ends_on' => $dayBefore])->save());
    }

    private function lockCategory(int $categoryId): void
    {
        WasteCategory::withTrashed()->whereKey($categoryId)->lockForUpdate()->first();
    }

    /** @return array{0: int, 1: ?int, 2: ?int, 3: string} */
    private function scopeArgs(MaterialPrice $p): array
    {
        return [(int) $p->waste_category_id, $p->waste_item_id ? (int) $p->waste_item_id : null, $p->recycling_center_id ? (int) $p->recycling_center_id : null, $p->grade];
    }

    /** @return array<string, mixed> */
    private function scopeOf(MaterialPrice $p): array
    {
        return ['waste_category_id' => (int) $p->waste_category_id, 'waste_item_id' => $p->waste_item_id ? (int) $p->waste_item_id : null,
            'recycling_center_id' => $p->recycling_center_id ? (int) $p->recycling_center_id : null, 'grade' => $p->grade,
            'price_per_kg' => (string) $p->price_per_kg, 'starts_on' => $p->starts_on->toDateString()];
    }

    /**
     * Validated, normalised price fields. Throws 422 with a field error.
     *
     * @param  array<string, mixed>  $d
     * @return array<string, mixed>
     */
    private function clean(array $d): array
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        $grade = strtoupper(trim((string) ($d['grade'] ?? '')));
        if (! in_array($grade, MaterialGrade::suggestable(), true)) {
            $fail('grade', 'Choose grade A, B or C. Rejected material has no price.');
        }
        $category = WasteCategory::query()->find((int) ($d['waste_category_id'] ?? 0));
        if (! $category) {
            $fail('waste_category_id', 'Choose a material.');
        }
        $itemId = ! empty($d['waste_item_id']) ? (int) $d['waste_item_id'] : null;
        if ($itemId && ! WasteItem::query()->whereKey($itemId)->where('waste_category_id', $category->id)->exists()) {
            $fail('waste_item_id', 'This item is not part of the chosen material.');
        }
        $centerId = ! empty($d['recycling_center_id']) ? (int) $d['recycling_center_id'] : null;
        if ($centerId && ! RecyclingCenter::query()->whereKey($centerId)->exists()) {
            $fail('recycling_center_id', 'Choose an existing recycling center.');
        }
        try {
            $amount = Money::parse((string) ($d['price_per_kg'] ?? ''), 2, false, 8);
        } catch (InvalidArgumentException) {
            $fail('price_per_kg', 'Enter the price per kg in BDT, with at most 2 decimals.');
        }
        if (Money::isZero($amount)) {
            $fail('price_per_kg', 'The price must be more than 0.');
        }
        try {
            $start = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($d['starts_on'] ?? ''));
        } catch (Throwable) {
            $start = false;
        }
        if (! $start || $start->format('Y-m-d') !== (string) $d['starts_on']) {
            $fail('starts_on', 'Enter the start date as YYYY-MM-DD.');
        }

        return [
            'waste_category_id' => $category->id, 'waste_item_id' => $itemId, 'recycling_center_id' => $centerId, 'grade' => $grade,
            'price_per_kg' => $amount, 'starts_on' => $start->format('Y-m-d'),
            'note' => isset($d['note']) && trim((string) $d['note']) !== '' ? mb_substr(trim(strip_tags((string) $d['note'])), 0, 255) : null,
        ];
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: array<int, list<string>>} */
    private function parseCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        $rows = array_values(array_filter(preg_split('/\r\n|\n|\r/', trim($csv)) ?: [], fn ($l) => trim($l) !== ''));
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'The file is empty.']);
        }
        $header = array_map(fn ($h) => strtolower(trim($h)), str_getcsv(array_shift($rows)));
        $need = ['category', 'grade', 'price_per_kg', 'starts_on'];
        if ($missing = array_diff($need, $header)) {
            throw ValidationException::withMessages(['file' => 'Missing columns: '.implode(', ', $missing).'. Use: category, item, center_id, grade, price_per_kg, starts_on, note.']);
        }
        if (count($rows) > 500) {
            throw ValidationException::withMessages(['file' => 'At most 500 prices per file.']);
        }
        $categories = WasteCategory::query()->get(['id', 'slug', 'name']);
        $lines = [];
        $errors = [];
        $seen = [];
        foreach ($rows as $i => $raw) {
            $n = $i + 2; // line number in the file (1 = header)
            $cells = str_getcsv($raw);
            $r = [];
            foreach ($header as $k => $h) {
                $r[$h] = trim((string) ($cells[$k] ?? ''));
            }
            $cat = $categories->first(fn ($c) => strcasecmp($c->slug, $r['category']) === 0 || strcasecmp($c->name, $r['category']) === 0);
            if (! $cat) {
                $errors[$n][] = "Unknown material \"{$r['category']}\".";

                continue;
            }
            $itemId = null;
            if (($r['item'] ?? '') !== '') {
                $itemId = WasteItem::query()->where('waste_category_id', $cat->id)->where(fn ($q) => $q->where('slug', $r['item'])->orWhere('name', $r['item']))->value('id');
                if (! $itemId) {
                    $errors[$n][] = "Unknown item \"{$r['item']}\" for {$cat->name}.";

                    continue;
                }
            }
            try {
                $clean = $this->clean(['waste_category_id' => $cat->id, 'waste_item_id' => $itemId, 'recycling_center_id' => $r['center_id'] ?? null,
                    'grade' => $r['grade'], 'price_per_kg' => $r['price_per_kg'], 'starts_on' => $r['starts_on'], 'note' => $r['note'] ?? null]);
            } catch (ValidationException $e) {
                $errors[$n] = array_merge($errors[$n] ?? [], collect($e->errors())->flatten()->all());

                continue;
            }
            $key = implode('|', [$clean['waste_category_id'], $clean['waste_item_id'], $clean['recycling_center_id'], $clean['grade']]);
            if (isset($seen[$key])) {
                $errors[$n][] = "Same material, item, center and grade as line {$seen[$key]}. Put one price per material in a file.";

                continue;
            }
            $seen[$key] = $n;
            $lines[$n] = $clean;
        }

        return [$lines, $errors];
    }

    /** Suggestions waiting for an admin. @return Collection<int, MaterialPrice> */
    public function waiting(): Collection
    {
        return MaterialPrice::query()->where('status', MaterialPriceStatus::Suggested->value)->with(['category', 'item', 'center', 'creator'])->orderBy('created_at')->get();
    }
}
