<?php

namespace App\Http\Requests\RecyclingCenter;

use Illuminate\Foundation\Http\FormRequest;

/** POST …/special-hours: a date closed, or with other times, and why. */
class SpecialHourRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'is_closed' => ['required', 'boolean'],
            'opens_at' => ['nullable', 'required_if:is_closed,false,0', 'date_format:H:i'],
            'closes_at' => ['nullable', 'required_if:is_closed,false,0', 'date_format:H:i'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }
}
