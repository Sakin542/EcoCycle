<?php

namespace App\Http\Requests\Collector;

use App\Enums\CollectorAvailability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/collectors (register) and PUT /admin/collectors/{id} (edit). Eligibility of the
 * user and the role rules are checked in CollectorService.
 */
class StoreCollectorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $id = $this->route('collector')?->id;

        return [
            'user_id' => [$creating ? 'required' : 'prohibited', 'integer', 'exists:users,id'],
            'employee_code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Z0-9-]+$/', Rule::unique('collectors', 'employee_code')->ignore($id)],
            'joining_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'service_area' => ['nullable', 'string', 'max:100'],
            'emergency_contact_name' => ['nullable', 'string', 'max:100'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'staff_notes' => ['nullable', 'string', 'max:2000'],
            'availability_status' => [$creating ? 'prohibited' : 'sometimes', Rule::enum(CollectorAvailability::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'employee_code.regex' => 'Use capital letters, digits and dashes, e.g. EMP-0007.',
            'employee_code.unique' => 'This employee code is already used.',
            'emergency_contact_phone.regex' => 'Enter a valid phone number.',
        ];
    }
}
