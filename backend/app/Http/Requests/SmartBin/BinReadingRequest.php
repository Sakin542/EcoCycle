<?php

namespace App\Http\Requests\SmartBin;

use Illuminate\Foundation\Http\FormRequest;

/** POST …/readings: a fill level 0–100 %, optionally when (not in the future) and a note. */
class BinReadingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fill_percentage' => ['required', 'integer', 'between:0,100'],
            'recorded_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
