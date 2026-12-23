<?php

namespace App\Http\Requests\WasteReport;

use App\Http\Requests\WasteReport\Concerns\WasteReportRules;
use App\Services\WasteReportImageService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /waste-reports (multipart/form-data with images[]). user_id always comes from the token. */
class StoreWasteReportRequest extends FormRequest
{
    use WasteReportRules;

    public function authorize(): bool
    {
        return true; // Route middleware checks waste-reports.create.
    }

    public function rules(): array
    {
        return $this->reportRules(partial: false) + [
            'images' => ['required_if:report_type,illegal_dumping', 'array', 'max:'.WasteReportImageService::MAX_IMAGES],
        ] + $this->imageRules();
    }

    public function messages(): array
    {
        return $this->reportMessages();
    }
}
