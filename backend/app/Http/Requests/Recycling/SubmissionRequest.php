<?php

namespace App\Http\Requests\Recycling;

use App\Enums\SubmissionMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST / PUT /recycling/submissions (STEP 18). Business checks (center, day, limits) are in SubmissionRules. */
class SubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $s = $this->isMethod('put') || $this->isMethod('patch') ? ['sometimes'] : [];
        $max = (int) config('ecocycle.recycling.max_items');

        return [
            'recycling_center_id' => [...$s, 'required', 'integer', 'min:1'],
            'method' => [...$s, 'required', Rule::enum(SubmissionMethod::class)],
            'planned_date' => [...$s, 'required', 'date_format:Y-m-d'],
            'address_id' => ['nullable', 'integer', 'min:1', 'required_if:method,pickup'],
            'pickup_time_slot_id' => ['nullable', 'integer', 'min:1', 'required_if:method,pickup'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'submit' => ['nullable', 'boolean'],
            'items' => [...$s, 'required', 'array', 'min:1', "max:{$max}"],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.waste_category_id' => ['required', 'integer', 'min:1'],
            'items.*.waste_item_id' => ['nullable', 'integer', 'min:1'],
            'items.*.estimated_quantity' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'items.*.estimated_unit' => ['required', Rule::in(['kg', 'item', 'liter'])],
            'items.*.note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.max' => 'Up to '.config('ecocycle.recycling.max_items').' materials per submission.',
            'items.*.estimated_quantity.gt' => 'The quantity must be more than zero.',
            'address_id.required_if' => 'Choose the address for the pickup.',
            'pickup_time_slot_id.required_if' => 'Choose a pickup time.',
        ];
    }
}
