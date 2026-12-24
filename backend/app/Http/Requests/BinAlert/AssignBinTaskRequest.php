<?php

namespace App\Http\Requests\BinAlert;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/bin-collection-tasks/{task}/assign: collector, optional vehicle, date and slot. */
class AssignBinTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'collector_id' => ['required', 'integer', Rule::exists('collectors', 'id')->whereNull('deleted_at')],
            'vehicle_id' => ['nullable', 'integer', Rule::exists('vehicles', 'id')],
            'planned_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'pickup_time_slot_id' => ['nullable', 'integer', Rule::exists('pickup_time_slots', 'id')],
        ];
    }
}
