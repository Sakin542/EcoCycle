<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinProblemType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /bins/{bin}/reports (multipart, STEP 15): a resident's report. A photo is required for
 * full and overflowing; the phone location is optional (latitude and longitude together).
 * Residents never send a fill level.
 */
class ResidentBinReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(BinProblemType::residentTypes())],
            'note' => ['nullable', 'string', 'max:1000'],
            'photo' => ['nullable', 'required_if:type,full,overflowing', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.smart_bins.max_photo_kb')],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
        ];
    }

    public function messages(): array
    {
        return [
            'type.in' => 'Choose full, overflowing, damaged, blocked or lid broken.',
            'photo.required_if' => 'Add a photo of the bin for a full or overflowing report.',
        ];
    }
}
