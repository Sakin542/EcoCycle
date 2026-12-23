<?php

namespace App\Http\Requests\Vehicle;

use App\Enums\VehicleDocumentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Add a document, or renew one (type comes from the document being renewed). */
class VehicleDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => [$this->route('document') ? 'prohibited' : 'required', Rule::enum(VehicleDocumentType::class)],
            'document_number' => ['nullable', 'string', 'max:60'],
            'issuer' => ['nullable', 'string', 'max:100'],
            'starts_on' => ['nullable', 'date'],
            'expires_on' => ['nullable', 'date', 'after_or_equal:starts_on'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'file' => ['nullable', 'file', 'max:'.config('ecocycle.vehicles.max_upload_kb')],
        ];
    }
}
