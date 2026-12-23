<?php

namespace App\Http\Requests\WasteReport;

use App\Http\Requests\WasteReport\Concerns\WasteReportRules;
use App\Services\WasteReportImageService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /waste-reports/{id}/images (multipart/form-data with images[]). */
class StoreWasteReportImagesRequest extends FormRequest
{
    use WasteReportRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['images' => ['required', 'array', 'min:1', 'max:'.WasteReportImageService::MAX_IMAGES]] + $this->imageRules();
    }

    public function messages(): array
    {
        return $this->reportMessages() + ['images.required' => 'Choose at least one photo.'];
    }
}
