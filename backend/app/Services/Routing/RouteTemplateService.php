<?php

namespace App\Services\Routing;

use App\Exceptions\ApiException;
use App\Models\CollectionRoute;
use App\Models\RouteTemplate;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reusable routes (STEP 13). generate() makes a DRAFT route for a date from the template's
 * matching unrouted pickups. It is idempotent: a template has at most one route per date
 * (unique index), so pressing it twice returns the same route. The route copies the
 * template's values, so changing the template later never changes routes already made.
 */
class RouteTemplateService
{
    public function __construct(private readonly CollectionRouteService $routes) {}

    /** @param array<string, mixed> $data */
    public function save(?RouteTemplate $template, User $actor, array $data): RouteTemplate
    {
        return DB::transaction(function () use ($template, $actor, $data) {
            $template ??= new RouteTemplate;
            $template->fill(array_intersect_key($data, array_flip($template->getFillable())));
            if (! $template->exists) {
                $template->forceFill(['created_by' => $actor->id]);
            }
            $template->save();
            if (array_key_exists('areas', $data)) {
                $template->areas()->delete();
                foreach ($data['areas'] as $area) {
                    $template->areas()->create(array_intersect_key($area, array_flip(['district', 'upazila', 'area'])));
                }
            }

            return $template->load('areas');
        });
    }

    /** @return array{route: CollectionRoute, created: bool} */
    public function generate(RouteTemplate $template, User $actor, string $date): array
    {
        $day = Carbon::parse($date, config('ecocycle.collection.timezone'));
        if (! $template->is_active) {
            throw new ApiException('This template is paused. Turn it on first.', 409);
        }
        if (! $template->runsOn($day)) {
            throw ValidationException::withMessages(['date' => "{$template->name} does not run on ".$day->format('l').'s.']);
        }
        if ($existing = $this->existing($template, $day)) {
            return ['route' => $existing, 'created' => false];
        }

        $template->load('areas');
        $ids = $this->routes->unroutedQuery($day->toDateString(), $template->pickup_time_slot_id)
            ->when($template->areas->isNotEmpty(), fn ($q) => $q->whereHas('address', fn ($a) => $a->withTrashed()->where(function ($w) use ($template) {
                foreach ($template->areas as $area) {
                    $w->orWhere(function ($one) use ($area) {
                        $one->where('district', $area->district)
                            ->when($area->upazila, fn ($u) => $u->where('upazila', $area->upazila))
                            ->when($area->area, fn ($u) => $u->where('area', 'like', '%'.addcslashes($area->area, '%_\\').'%'));
                    });
                }
            })))
            ->orderBy('id')->limit((int) config('ecocycle.routes.max_stops'))->pluck('id')->all();

        try {
            $route = $this->routes->create($actor, [
                'name' => $template->name,
                'service_date' => $day->toDateString(),
                'pickup_time_slot_id' => $template->pickup_time_slot_id,
                'collector_id' => $template->preferred_collector_id,
                'vehicle_id' => $template->preferred_vehicle_id,
                'start_label' => $template->start_label,
                'start_latitude' => $template->start_latitude,
                'start_longitude' => $template->start_longitude,
                'end_label' => $template->end_label,
                'end_latitude' => $template->end_latitude,
                'end_longitude' => $template->end_longitude,
                'notes' => $template->notes,
                'collection_request_ids' => $ids,
            ], $template->id);
        } catch (UniqueConstraintViolationException) {
            // Pressed twice at the same moment: the other request made it.
            return ['route' => $this->existing($template, $day), 'created' => false];
        }

        return ['route' => $route, 'created' => true];
    }

    private function existing(RouteTemplate $template, Carbon $day): ?CollectionRoute
    {
        return CollectionRoute::query()->where('route_template_id', $template->id)->whereDate('service_date', $day->toDateString())->first();
    }
}
