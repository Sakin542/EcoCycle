<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\MaintenanceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(MaintenanceType::class)],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'scheduled_for' => ['nullable', 'date'],
            'odometer_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'workshop' => ['nullable', 'string', 'max:150'],
            'next_due_on' => ['nullable', 'date'],
            'next_due_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'status' => ['prohibited'],
            'cost' => ['prohibited'],
        ];
    }
}
