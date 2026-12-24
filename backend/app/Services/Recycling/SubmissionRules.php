<?php

namespace App\Services\Recycling;

use App\Enums\CatalogStatus;
use App\Enums\CenterOperatingStatus;
use App\Enums\Recyclability;
use App\Models\RecyclingCenter;
use App\Models\WasteCategory;
use App\Models\WasteItem;
use App\Services\RecyclingCenters\CenterHoursService;
use App\Services\RecyclingCenters\CenterMaterialService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The checks every submission passes (STEP 18), in one place so the resident form, the
 * nearest-center suggestion and the center see the same answer:
 * - materials: active and recyclable; hazardous and e-waste are not submitted here yet;
 * - the center: verified, active, taking waste and open that day;
 * - every material accepted by that center, each quantity inside its limits.
 * Problems name the material, e.g. "Glass: Gazipur Circular Materials does not accept it".
 */
class SubmissionRules
{
    public function __construct(
        private readonly CenterHoursService $hours,
        private readonly CenterMaterialService $materials,
    ) {}

    public function tz(): string
    {
        return (string) config('ecocycle.recycling.timezone');
    }

    /**
     * The materials a resident may choose, with blocked ones (hazardous, e-waste) and their
     * safety text so the form can explain why they are not offered.
     *
     * @return array{materials: list<array<string, mixed>>, not_here: list<array<string, mixed>>}
     */
    public function residentMaterials(): array
    {
        $blocked = config('ecocycle.recycling.blocked_category_slugs');
        $cats = WasteCategory::query()->where('status', CatalogStatus::Active->value)
            ->with(['wasteItems' => fn ($q) => $q->where('status', CatalogStatus::Active->value)->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get();
        $out = ['materials' => [], 'not_here' => []];
        foreach ($cats as $c) {
            if (in_array($c->slug, $blocked, true)) {
                $out['not_here'][] = ['id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'safety_notice' => $c->safety_notice ?: $c->disposal_guidance,
                    'message' => "{$c->name} cannot be submitted here yet. Please follow the safety advice."];

                continue;
            }
            if ($c->recyclable === Recyclability::No) {
                continue;
            }
            $out['materials'][] = [
                'id' => $c->id, 'name' => $c->name, 'slug' => $c->slug, 'unit' => $c->unit?->value, 'icon' => $c->icon,
                'recycling_info' => $c->recycling_info,
                'items' => $c->wasteItems->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values()->all(),
            ];
        }

        return $out;
    }

    /**
     * Checks the materials themselves; returns their models keyed by input index.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<int, array{category: WasteCategory, item: ?WasteItem}>
     */
    public function checkMaterials(array $items, string $field = 'items'): array
    {
        $blocked = config('ecocycle.recycling.blocked_category_slugs');
        $cats = WasteCategory::query()->whereIn('id', array_column($items, 'waste_category_id'))->get()->keyBy('id');
        $wasteItems = WasteItem::query()->whereIn('id', array_filter(array_column($items, 'waste_item_id')))->get()->keyBy('id');
        $seen = [];
        $out = [];
        foreach (array_values($items) as $i => $row) {
            $cat = $cats->get($row['waste_category_id'] ?? 0);
            if (! $cat || $cat->status !== CatalogStatus::Active) {
                throw ValidationException::withMessages(["{$field}.{$i}.waste_category_id" => 'Choose an active material.']);
            }
            if (in_array($cat->slug, $blocked, true)) {
                throw ValidationException::withMessages(["{$field}.{$i}.waste_category_id" => "{$cat->name} cannot be submitted here yet. ".($cat->safety_notice ?: 'Please follow the safety advice.')]);
            }
            if ($cat->recyclable === Recyclability::No) {
                throw ValidationException::withMessages(["{$field}.{$i}.waste_category_id" => "{$cat->name} is not recyclable."]);
            }
            $item = null;
            if (! empty($row['waste_item_id'])) {
                $item = $wasteItems->get($row['waste_item_id']);
                if (! $item || (int) $item->waste_category_id !== (int) $cat->id || $item->status !== CatalogStatus::Active) {
                    throw ValidationException::withMessages(["{$field}.{$i}.waste_item_id" => "Choose an active item of {$cat->name}."]);
                }
            }
            $key = $cat->id.':'.($item?->id ?? 0);
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["{$field}.{$i}" => ($item?->name ?? $cat->name).' is in the list twice. Add the quantities together.']);
            }
            $seen[$key] = true;
            $out[$i] = ['category' => $cat, 'item' => $item];
        }

        return $out;
    }

    /** Material label for messages: "Plastic · PET bottles". */
    public function label(WasteCategory $cat, ?WasteItem $item): string
    {
        return $item ? "{$cat->name} · {$item->name}" : $cat->name;
    }

    /** Why the center cannot take waste on that date (null = it can). */
    public function centerProblem(RecyclingCenter $center, Carbon|string $date): ?string
    {
        if (! $center->isPublic()) {
            return 'This center is not available.';
        }
        $day = Carbon::parse($date instanceof Carbon ? $date->toDateString() : $date, $this->tz())->startOfDay();
        $status = $center->operating_status ?? CenterOperatingStatus::Open;
        if ($status === CenterOperatingStatus::PermanentlyClosed || $status === CenterOperatingStatus::Full) {
            return "{$center->name} is not taking waste ({$status->label()}).";
        }
        if ($status === CenterOperatingStatus::TemporarilyClosed && (! $center->reopens_on || $center->reopens_on->gt($day))) {
            return "{$center->name} is temporarily closed".($center->reopens_on ? ' until '.$center->reopens_on->format('j M') : '').'.';
        }
        if ($center->hours()->doesntExist() && $center->specialHours()->doesntExist()) {
            return "{$center->name} has not published its opening hours.";
        }
        if (! $this->hours->periodsOn($center, $day)) {
            return "{$center->name} is closed on ".$day->format('l j M').'.';
        }

        return null;
    }

    /**
     * Per material: why this center cannot take it (null = fine).
     *
     * @param  list<array<string, mixed>>  $items  input rows (estimated_quantity, estimated_unit)
     * @param  array<int, array{category: WasteCategory, item: ?WasteItem}>  $resolved
     * @return array<int, ?string>
     */
    public function materialProblems(RecyclingCenter $center, array $items, array $resolved): array
    {
        $center->loadMissing('materials');
        $out = [];
        foreach (array_values($items) as $i => $row) {
            ['category' => $cat, 'item' => $item] = $resolved[$i];
            $name = $this->label($cat, $item);
            $rule = $this->materials->ruleFor($center, (int) $cat->id, $item?->id);
            if (! $rule) {
                $out[$i] = "{$name}: {$center->name} does not accept it.";

                continue;
            }
            $qty = isset($row['estimated_quantity']) ? (float) $row['estimated_quantity'] : null;
            $unit = $row['estimated_unit'] ?? 'kg';
            $out[$i] = null;
            if ($qty !== null && $unit === 'kg') {
                if ($rule->min_kg !== null && $qty < (float) $rule->min_kg) {
                    $out[$i] = "{$name}: {$center->name} takes at least {$rule->min_kg} kg per delivery.";
                } elseif ($rule->max_kg !== null && $qty > (float) $rule->max_kg) {
                    $out[$i] = "{$name}: {$center->name} takes at most {$rule->max_kg} kg per delivery.";
                } elseif ($rule->daily_limit_kg !== null && $qty > (float) $rule->daily_limit_kg) {
                    $out[$i] = "{$name}: more than {$center->name}'s daily limit of {$rule->daily_limit_kg} kg.";
                }
            }
        }

        return $out;
    }

    /**
     * Throws a validation error naming the first problem (center, day, then each material).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function assertCenterCanTake(RecyclingCenter $center, string $date, array $items, ?array $resolved = null): void
    {
        if ($problem = $this->centerProblem($center, $date)) {
            throw ValidationException::withMessages(['recycling_center_id' => $problem]);
        }
        $resolved ??= $this->checkMaterials($items);
        $errors = [];
        foreach ($this->materialProblems($center, $items, $resolved) as $i => $msg) {
            if ($msg) {
                $errors["items.{$i}.waste_category_id"] = $msg;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return Collection<int, RecyclingCenter> */
    public function candidates(): Collection
    {
        return RecyclingCenter::query()->publicVisible()->with(['materials', 'hours', 'specialHours'])->get();
    }
}
