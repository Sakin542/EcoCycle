<?php

namespace App\Http\Requests\Collection;

use App\Enums\MissedPickupReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /missed-pickups (multipart when a photo is attached). Ownership is checked in MissedPickupService. */
class StoreMissedPickupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'collection_request_id' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::enum(MissedPickupReason::class)],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:min_width=100,min_height=100'],
        ];
    }
}
