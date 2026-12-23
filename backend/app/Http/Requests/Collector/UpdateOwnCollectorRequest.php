<?php

namespace App\Http\Requests\Collector;

use App\Enums\CollectorAvailability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /collector/profile: a collector changes only their availability and emergency contact. */
class UpdateOwnCollectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'availability_status' => ['sometimes', Rule::enum(CollectorAvailability::class)],
            'emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            // Anything else (employee code, notes, verification) is staff-only and refused.
            'employee_code' => ['prohibited'],
            'staff_notes' => ['prohibited'],
            'verification_status' => ['prohibited'],
            'service_area' => ['prohibited'],
            'joining_date' => ['prohibited'],
        ];
    }
}
