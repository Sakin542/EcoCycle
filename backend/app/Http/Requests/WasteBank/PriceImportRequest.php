<?php

namespace App\Http\Requests\WasteBank;

use Illuminate\Foundation\Http\FormRequest;

/** POST /admin/material-prices/import (STEP 19): a CSV file; `commit` false = preview only. */
class PriceImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel', 'max:512'],
            'commit' => ['sometimes', 'boolean'],
            'confirm' => ['sometimes', 'boolean'],
        ];
    }
}
