<?php

namespace App\Http\Requests\Collection;

use Illuminate\Foundation\Http\FormRequest;

/** GET /pickup-time-slots/availability?date=Y-m-d&address_id= */
class AvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'address_id' => ['nullable', 'integer', 'min:1'],
            'ignore_request_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
