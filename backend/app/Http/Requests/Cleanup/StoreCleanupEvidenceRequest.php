<?php

namespace App\Http\Requests\Cleanup;

use App\Enums\CleanupEvidenceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /cleanup-assignments/{id}/evidence (multipart): before or after photos.
 * The service also decodes every file to prove it is a real image of the declared type.
 */
class StoreCleanupEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $max = (int) config('ecocycle.cleanup.max_photos_per_type');

        return [
            'image_type' => ['required', Rule::enum(CleanupEvidenceType::class)],
            'images' => ['required', 'array', 'min:1', "max:{$max}"],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'mimetypes:image/jpeg,image/png,image/webp',
                'max:'.(int) config('ecocycle.cleanup.max_photo_kb'), 'dimensions:min_width=100,min_height=100,max_width=8192,max_height=8192'],
            'description' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'captured_at' => ['nullable', 'date', 'before_or_equal:now', 'after:-1 year'],
        ];
    }

    public function messages(): array
    {
        return [
            'images.required' => 'Choose at least one photo.',
            'images.*.image' => 'Each photo must be a JPG, PNG or WebP image.',
            'images.*.mimes' => 'Each photo must be a JPG, PNG or WebP image.',
            'images.*.mimetypes' => 'Each photo must be a JPG, PNG or WebP image.',
            'images.*.max' => 'Each photo must be '.((int) config('ecocycle.cleanup.max_photo_kb') / 1024).' MB or smaller.',
            'images.*.dimensions' => 'Photos must be at least 100 × 100 pixels.',
            'captured_at.before_or_equal' => 'The photo time can’t be in the future.',
        ];
    }
}
