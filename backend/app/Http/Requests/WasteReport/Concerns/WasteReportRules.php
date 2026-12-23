<?php

namespace App\Http\Requests\WasteReport\Concerns;

use App\Enums\WasteReportPriority;
use App\Enums\WasteReportType;
use App\Services\WasteReportImageService;
use Illuminate\Validation\Rule;

/** Field rules shared by creating and editing a waste report. */
trait WasteReportRules
{
    /**
     * @param  bool  $partial  true for updates: every field optional
     * @return array<string, mixed>
     */
    protected function reportRules(bool $partial): array
    {
        $req = fn (string ...$rules) => $partial ? ['sometimes', ...$rules] : $rules;
        $categoryOptional = implode(',', array_map(fn ($t) => $t->value, array_filter(WasteReportType::cases(), fn ($t) => ! $t->requiresCategory())));

        return [
            'title' => $req('required', 'string', 'min:5', 'max:150'),
            'description' => $req('required', 'string', 'min:10', 'max:2000'),
            'report_type' => $req('required', Rule::enum(WasteReportType::class)),
            // Only active, not archived categories (STEP 07); optional where the waste may be mixed.
            'waste_category_id' => [
                ...($partial ? ['sometimes'] : ["required_unless:report_type,{$categoryOptional}"]),
                'nullable', 'integer',
                Rule::exists('waste_categories', 'id')->where('status', 'active')->whereNull('deleted_at'),
            ],
            // The reporter's own saved address only.
            'address_id' => ['sometimes', 'nullable', 'integer',
                Rule::exists('addresses', 'id')->where('user_id', $this->user()->id)->whereNull('deleted_at')],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'location_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'observed_at' => ['sometimes', 'nullable', 'date', 'before_or_equal:now', 'after:'.now()->subYear()->toDateString()],
            'priority' => ['sometimes', Rule::enum(WasteReportPriority::class)],
            'is_anonymous_public' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    protected function imageRules(): array
    {
        return [
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.WasteReportImageService::MAX_KB,
                'dimensions:min_width=100,min_height=100,max_width=4096,max_height=4096'],
        ];
    }

    /** @return array<string, string> */
    protected function reportMessages(): array
    {
        return [
            'waste_category_id.required_unless' => 'Choose the type of waste.',
            'waste_category_id.exists' => 'Choose one of the active waste categories.',
            'address_id.exists' => 'Choose one of your saved addresses.',
            'latitude.between' => 'Latitude must be between -90 and 90.',
            'longitude.between' => 'Longitude must be between -180 and 180.',
            'observed_at.before_or_equal' => 'The date you saw it can’t be in the future.',
            'observed_at.after' => 'Only waste seen within the last year can be reported.',
            'images.required' => 'Add at least one photo of the dumped waste.',
            'images.max' => 'Add at most '.WasteReportImageService::MAX_IMAGES.' photos.',
            'images.*.image' => 'Each photo must be a JPG, PNG or WebP image.',
            'images.*.mimes' => 'Each photo must be a JPG, PNG or WebP image.',
            'images.*.max' => 'Each photo must be 5 MB or smaller.',
            'images.*.dimensions' => 'Each photo must be between 100 and 4096 pixels on each side.',
        ];
    }
}
