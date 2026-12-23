<?php

namespace App\Http\Requests\Collection;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /admin/collections/{id}/schedule and /reschedule. Scheduling may keep the booked
 * date and slot; rescheduling needs both. Capacity is checked in the service.
 */
class ScheduleCollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $required = $this->routeIs('api.v1.admin.collections.reschedule') ? 'required' : 'nullable';

        return [
            'requested_date' => [$required, 'date_format:Y-m-d', 'after_or_equal:today'],
            'pickup_time_slot_id' => [$required, 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
