<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\UsagePurpose;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Start a trip, record a finished one (staff), end one, or correct one (collector, PATCH). */
class UsageLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date'],
            'start_odometer_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'end_odometer_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'purpose' => ['nullable', Rule::enum(UsagePurpose::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'collector_id' => ['nullable', 'integer', 'exists:collectors,id'],
        ];
    }
}
