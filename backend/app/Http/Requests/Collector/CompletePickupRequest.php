<?php

namespace App\Http\Requests\Collector;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /collector/collections/{id}/complete (multipart): weight in kg and a proof photo
 * are required. The service also decodes the photo to prove it is a real image.
 */
class CompletePickupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'actual_weight' => ['required', 'numeric', 'gt:0', 'max:100000'],
            'actual_quantity' => ['nullable', 'numeric', 'gt:0', 'max:100000'],
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp', 'max:5120'],
            'partial' => ['nullable', 'boolean'],
            'failure_reason' => ['nullable', 'string', 'max:255', 'required_if_accepted:partial'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
        ];
    }

    public function messages(): array
    {
        return [
            'actual_weight.required' => 'Record the weight collected, in kg.',
            'photo.required' => 'Add a proof photo of the collection.',
            'photo.image' => 'The proof must be a JPG, PNG or WebP photo.',
            'photo.mimes' => 'The proof must be a JPG, PNG or WebP photo.',
            'photo.mimetypes' => 'The proof must be a JPG, PNG or WebP photo.',
            'photo.max' => 'The photo must be 5 MB or smaller.',
            'failure_reason.required_if_accepted' => 'Say what was left behind and why.',
        ];
    }
}
