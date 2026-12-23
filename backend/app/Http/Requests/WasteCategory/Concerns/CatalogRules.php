<?php

namespace App\Http\Requests\WasteCategory\Concerns;

use Illuminate\Validation\Rule;

/** Validation pieces shared by the category and item requests. */
trait CatalogRules
{
    /** @return array<int, mixed> */
    protected function imageRules(): array
    {
        // `image` rejects SVG (it can carry scripts); mimes checks the real file content.
        return ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048',
            'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096'];
    }

    /** @return array<int, mixed> */
    protected function slugRules(int $max = 120): array
    {
        return ['sometimes', 'nullable', 'string', 'min:2', "max:{$max}", 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'];
    }

    /** @return array<int, mixed> */
    protected function booleanQuery(): array
    {
        return ['nullable', Rule::in(['0', '1', 'true', 'false', 0, 1, true, false])];
    }

    /** @return array<int, mixed> */
    protected function perPage(): array
    {
        return ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')];
    }

    /** @return array<string, string> */
    protected function imageMessages(string $field = 'image'): array
    {
        return [
            "{$field}.mimes" => 'Upload a JPG, PNG or WebP image.',
            "{$field}.image" => 'Upload a JPG, PNG or WebP image.',
            "{$field}.max" => 'The image must be 2 MB or smaller.',
            "{$field}.dimensions" => 'The image must be between 64×64 and 4096×4096 pixels.',
            'slug.regex' => 'Use lowercase letters, numbers and single hyphens only (for example e-waste).',
        ];
    }
}
