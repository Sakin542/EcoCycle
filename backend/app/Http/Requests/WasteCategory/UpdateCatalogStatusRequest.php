<?php

namespace App\Http\Requests\WasteCategory;

use App\Enums\CatalogStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /admin/waste-categories/{id}/status and /admin/waste-items/{id}/status. */
class UpdateCatalogStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['status' => ['required', Rule::enum(CatalogStatus::class)]];
    }
}
