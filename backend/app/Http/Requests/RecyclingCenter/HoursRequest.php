<?php

namespace App\Http\Requests\RecyclingCenter;

use Illuminate\Foundation\Http\FormRequest;

/** PUT …/hours: every weekly period (more than one per day allowed; overlaps refused by the service). */
class HoursRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'periods' => ['present', 'array', 'max:50'],
            'periods.*.weekday' => ['required', 'integer', 'between:1,7'],
            'periods.*.opens_at' => ['required', 'date_format:H:i'],
            'periods.*.closes_at' => ['required', 'date_format:H:i'],
        ];
    }
}
