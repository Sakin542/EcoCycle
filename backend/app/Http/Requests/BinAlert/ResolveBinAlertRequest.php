<?php

namespace App\Http\Requests\BinAlert;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH …/{alert}/resolve: a note (required by the service while the cause still exists). */
class ResolveBinAlertRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['resolution_note' => ['nullable', 'string', 'max:255']];
    }
}
