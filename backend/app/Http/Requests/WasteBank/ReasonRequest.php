<?php

namespace App\Http\Requests\WasteBank;

use Illuminate\Foundation\Http\FormRequest;

/** Any waste bank or price action that needs a written reason (reject, cancel, freeze, ...). */
class ReasonRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
