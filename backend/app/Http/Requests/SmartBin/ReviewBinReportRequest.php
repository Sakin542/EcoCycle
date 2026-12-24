<?php

namespace App\Http\Requests\SmartBin;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST …/bin-reports/{report}/confirm | reject (STEP 15). Confirming full / overflowing needs
 * the real level; rejecting needs a reason. Collectors send where they are (they must be at the bin).
 */
class ReviewBinReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $reject = str_ends_with($this->path(), '/reject');

        return [
            'fill_percentage' => ['nullable', 'integer', 'between:0,100'],
            'note' => [$reject ? 'required' : 'nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ];
    }

    public function messages(): array
    {
        return ['note.required' => 'Say why the report is not confirmed (the resident sees it).'];
    }
}
