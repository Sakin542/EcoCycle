<?php

namespace App\Http\Requests\Collection;

use App\Enums\CollectionStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PATCH /collector/collections/{id}/status (multipart when a proof photo is sent). */
class CollectorProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in([
                CollectionStatus::EnRoute->value, CollectionStatus::Arrived->value, CollectionStatus::Collecting->value,
                CollectionStatus::Collected->value, CollectionStatus::PartiallyCollected->value, CollectionStatus::Missed->value,
                CollectionStatus::Delivered->value,
            ])],
            'actual_weight' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'actual_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'failure_reason' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'proof_image' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }
}
