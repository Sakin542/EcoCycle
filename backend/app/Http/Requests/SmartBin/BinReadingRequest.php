<?php

namespace App\Http\Requests\SmartBin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST …/readings: a fill level 0–100 %, optionally when (not in the future) and a note.
 * STEP 15: client_key, a unique key per update (e.g. a UUID): sending it again never saves twice.
 */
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
            'client_key' => ['nullable', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ];
    }
}
