<?php

namespace App\Http\Requests\Collection;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/missed-pickups/{id}/review and /resolve. */
class ReviewMissedPickupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        if ($this->routeIs('api.v1.admin.missed-pickups.resolve')) {
            return [
                'action' => ['required', Rule::in(['reschedule', 'resolve'])],
                'requested_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', 'required_if:action,reschedule'],
                'pickup_time_slot_id' => ['nullable', 'integer', 'min:1', 'required_if:action,reschedule'],
                'collector_id' => ['nullable', 'integer', 'min:1'],
                'vehicle_id' => ['nullable', 'integer', 'min:1'],
                'resolution_notes' => ['required', 'string', 'min:5', 'max:2000'],
            ];
        }

        return [
            'status' => ['required', Rule::in(['under_review', 'confirmed', 'rejected'])],
            'review_notes' => ['nullable', 'string', 'max:2000', 'required_if:status,rejected'],
        ];
    }
}
