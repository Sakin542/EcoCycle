<?php

namespace App\Http\Requests\Vehicle;

use Illuminate\Foundation\Http\FormRequest;

class AssignVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'collector_id' => ['required', 'integer', 'exists:collectors,id'],
            'notes' => ['nullable', 'string', 'max:255'],
            // Must be true to replace the vehicle's current collector (or the collector's current vehicle).
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
