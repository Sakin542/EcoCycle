<?php

namespace App\Http\Requests\Collection;

use Illuminate\Foundation\Http\FormRequest;

/** POST / PUT /admin/pickup-time-slots. Slots must lie inside the configured operating hours. */
class PickupTimeSlotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $optional = $this->isMethod('PUT') ? 'sometimes' : 'required';
        $hours = config('ecocycle.collection.operating_hours');

        return [
            'name' => [$optional, 'string', 'max:60'],
            'start_time' => [$optional, 'date_format:H:i', "after_or_equal:{$hours['start']}", "before:{$hours['end']}"],
            'end_time' => [$optional, 'date_format:H:i', 'after:start_time', "before_or_equal:{$hours['end']}"],
            'capacity' => [$optional, 'integer', 'min:1', 'max:1000'],
            'operating_days' => [$optional, 'array', 'min:1'],
            'operating_days.*' => ['integer', 'between:1,7', 'distinct'],
            'service_districts' => ['nullable', 'array'],
            'service_districts.*' => ['string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        $hours = config('ecocycle.collection.operating_hours');

        return [
            'start_time.after_or_equal' => "Slots start at {$hours['start']} or later.",
            'start_time.before' => "Slots must start before {$hours['end']}.",
            'end_time.before_or_equal' => "Slots end by {$hours['end']}.",
            'end_time.after' => 'The end time must be after the start time.',
        ];
    }
}
