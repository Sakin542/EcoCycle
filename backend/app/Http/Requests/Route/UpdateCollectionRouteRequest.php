<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/** PUT /admin/collection-routes/{route}: details, stops to add and stops to remove. */
class UpdateCollectionRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $max = (int) config('ecocycle.routes.max_stops');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'service_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'pickup_time_slot_id' => ['sometimes', 'nullable', 'integer', 'exists:pickup_time_slots,id'],
            'collector_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'vehicle_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'planned_start_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'add_request_ids' => ['nullable', 'array', "max:{$max}"],
            'add_request_ids.*' => ['integer', 'min:1'],
            'remove_stop_ids' => ['nullable', 'array'],
            'remove_stop_ids.*' => ['integer', 'min:1'],
            ...RoutePointRules::rules(sometimes: true),
        ];
    }
}
