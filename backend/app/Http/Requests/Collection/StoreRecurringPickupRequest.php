<?php

namespace App\Http\Requests\Collection;

use App\Enums\CollectionRequestType;
use App\Enums\RecurrenceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /recurring-pickups and PUT /recurring-pickups/{id} (fields optional on update). */
class StoreRecurringPickupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $optional = $this->isMethod('PUT') ? 'sometimes' : 'required';

        return [
            'address_id' => [$optional, 'integer', 'min:1'],
            'waste_category_id' => [$optional, 'integer', 'min:1'],
            'waste_item_id' => ['nullable', 'integer', 'min:1'],
            'request_type' => ['sometimes', Rule::enum(CollectionRequestType::class), Rule::notIn(['report_cleanup'])],
            'estimated_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'quantity_unit' => ['nullable', Rule::in(['kg', 'item', 'liter'])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'recurrence_type' => [$optional, Rule::enum(RecurrenceType::class)],
            'recurrence_interval' => ['nullable', 'integer', 'min:1', 'max:90', Rule::requiredIf(fn () => $this->input('recurrence_type') === 'custom')],
            'preferred_weekday' => ['nullable', 'integer', 'between:1,7', Rule::requiredIf(fn () => in_array($this->input('recurrence_type'), ['weekly', 'biweekly'], true))],
            'preferred_day_of_month' => ['nullable', 'integer', 'between:1,28', Rule::requiredIf(fn () => $this->input('recurrence_type') === 'monthly')],
            'preferred_time_slot_id' => [$optional, 'integer', 'min:1'],
            'start_date' => [$optional, 'date_format:Y-m-d', 'after_or_equal:today'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
    }

    public function messages(): array
    {
        return [
            'preferred_weekday.required' => 'Choose the day of the week.',
            'preferred_day_of_month.required' => 'Choose the day of the month (1–28).',
            'recurrence_interval.required' => 'Choose how many days apart the pickups are.',
            'end_date.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }
}
