<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST / PUT /admin/collection-routes/templates. */
class RouteTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $updating = $this->route('route_template') !== null;
        $s = $updating ? ['sometimes'] : [];

        return [
            'name' => [...$s, 'required', 'string', 'max:120', Rule::unique('route_templates', 'name')->ignore($this->route('route_template'))],
            'weekdays' => [...$s, 'required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'pickup_time_slot_id' => [...$s, 'nullable', 'integer', 'exists:pickup_time_slots,id'],
            'preferred_collector_id' => [...$s, 'nullable', 'integer', 'exists:collectors,id'],
            'preferred_vehicle_id' => [...$s, 'nullable', 'integer', 'exists:vehicles,id'],
            'notes' => [...$s, 'nullable', 'string', 'max:1000'],
            'is_active' => [...$s, 'boolean'],
            'areas' => [...$s, 'array', 'max:30'],
            'areas.*.district' => ['required', 'string', 'max:60'],
            'areas.*.upazila' => ['nullable', 'string', 'max:60'],
            'areas.*.area' => ['nullable', 'string', 'max:120'],
            ...RoutePointRules::rules(sometimes: $updating),
        ];
    }
}
