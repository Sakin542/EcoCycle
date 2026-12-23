<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\VehicleEnergyType;
use App\Enums\VehicleType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Create (POST) or update (PUT, partial) a vehicle. Uniqueness is checked by VehicleService (trimmed, any case, archived too). */
class StoreVehicleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $create = $this->isMethod('post');
        $req = $create ? 'required' : 'sometimes';

        return [
            'vehicle_code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\- ]+$/'],
            'registration_number' => [$req, 'string', 'max:40'],
            'chassis_number' => ['nullable', 'string', 'max:50'],
            'vehicle_type' => [$req, Rule::enum(VehicleType::class)],
            'brand' => ['nullable', 'string', 'max:60'],
            'model' => ['nullable', 'string', 'max:60'],
            'manufacture_year' => ['nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)],
            'colour' => ['nullable', 'string', 'max:30'],
            'energy_type' => ['nullable', Rule::enum(VehicleEnergyType::class)],
            'capacity' => [$req, 'numeric', 'gt:0', 'max:100000'],
            'volume_capacity_m3' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'photo' => ['nullable', 'file', 'max:'.config('ecocycle.vehicles.max_upload_kb')],
            // Status is changed through its own actions, never here.
            'current_status' => ['prohibited'],
            'odometer_km' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return ['capacity.gt' => 'Capacity must be more than 0 kg.'];
    }
}
