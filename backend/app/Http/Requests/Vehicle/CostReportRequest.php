<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\VehicleEnergyType;
use App\Enums\VehicleType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Defaults to this month (collection timezone). At most about a year. */
class CostReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from', function ($attr, $value, $fail) {
                if ($this->input('from') && $value && (strtotime($value) - strtotime($this->input('from'))) / 86400 > 370) {
                    $fail('Choose a period of at most a year.');
                }
            }],
            'vehicle_id' => ['nullable', 'integer', 'min:1'],
            'vehicle_type' => ['nullable', Rule::enum(VehicleType::class)],
            'energy_type' => ['nullable', Rule::enum(VehicleEnergyType::class)],
        ];
    }
}
