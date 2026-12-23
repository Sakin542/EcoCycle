<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/collection-routes. Pickups are checked again in CollectionRouteService. */
class StoreCollectionRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $max = (int) config('ecocycle.routes.max_stops');

        return [
            'name' => ['nullable', 'string', 'max:120'],
            'service_date' => ['required', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'exists:pickup_time_slots,id'],
            'collector_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'planned_start_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'collection_request_ids' => ['nullable', 'array', "max:{$max}"],
            'collection_request_ids.*' => ['integer', 'min:1'],
            ...RoutePointRules::rules(),
        ];
    }
}
