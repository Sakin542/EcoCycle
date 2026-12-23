<?php

namespace App\Http\Requests\Vehicle;

use Illuminate\Foundation\Http\FormRequest;

/** Completing needs a cost; 0 is allowed. */
class CompleteMaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'cost' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'odometer_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'workshop' => ['nullable', 'string', 'max:150'],
            'next_due_on' => ['nullable', 'date', 'after:today'],
            'next_due_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'description' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
