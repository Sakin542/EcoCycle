<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/** POST /collector/routes/{route}/finish: reasons for stops still open, keyed by stop id. */
class FinishRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reasons' => ['nullable', 'array'],
            'reasons.*' => ['nullable', 'string', 'max:255'],
        ];
    }
}
