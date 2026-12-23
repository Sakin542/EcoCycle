<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\VehicleEnergyType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** New fuel log (POST) or a collector's correction (PATCH, partial). total_cost is set by the server. */
class FuelLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $req = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'filled_at' => ['nullable', 'date'],
            'quantity' => [$req, 'numeric', 'gt:0', 'max:10000'],
            'unit_price' => [$req, 'numeric', 'min:0', 'max:100000'],
            'odometer_km' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'station' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'energy_type' => ['nullable', Rule::enum(VehicleEnergyType::class)],
            'receipt' => ['nullable', 'file', 'max:'.config('ecocycle.vehicles.max_upload_kb')],
            'total_cost' => ['prohibited'],
        ];
    }
}
