<?php

namespace App\Http\Requests\Verification;

use App\Http\Requests\WasteReport\Concerns\WasteReportRules;
use App\Services\WasteReportImageService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /waste-reports/{id}/additional-evidence (multipart): the reporter's reply to a request for evidence. */
class StoreAdditionalEvidenceRequest extends FormRequest
{
    use WasteReportRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'information' => ['nullable', 'string', 'max:2000', 'required_without:images'],
            'images' => ['nullable', 'array', 'max:'.WasteReportImageService::MAX_IMAGES],
        ] + $this->imageRules();
    }

    public function messages(): array
    {
        return $this->reportMessages() + ['information.required_without' => 'Add at least one photo or some more information.'];
    }
}
