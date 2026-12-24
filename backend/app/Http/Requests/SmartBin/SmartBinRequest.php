<?php

namespace App\Http\Requests\SmartBin;

use App\Enums\BinType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/smart-bins and PUT /admin/smart-bins/{bin} (multipart with `photo`, or POST with
 * _method=PUT). The location must be inside Bangladesh; uniqueness of the code and serial
 * number (archived bins too) and the 20 m warning are checked in SmartBinService.
 */
class SmartBinRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $updating = $this->route('smart_bin') !== null;
        $s = $updating ? ['sometimes'] : [];
        [$south, $west, $north, $east] = config('ecocycle.routes.bangladesh_bounds');

        return [
            'bin_code' => [...$s, 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-_]*$/'],
            'name' => [...$s, 'nullable', 'string', 'max:120'],
            'bin_type' => [...$s, 'required', Rule::enum(BinType::class)],
            'waste_category_id' => [...$s, 'nullable', 'integer', Rule::exists('waste_categories', 'id')->whereNull('deleted_at')],
            'latitude' => [...$s, 'required', 'numeric', "between:{$south},{$north}"],
            'longitude' => [...$s, 'required', 'numeric', "between:{$west},{$east}"],
            'division' => [...$s, 'nullable', 'string', 'max:60'],
            'district' => [...$s, 'required', 'string', 'max:60'],
            'upazila' => [...$s, 'nullable', 'string', 'max:60'],
            'area' => [...$s, 'nullable', 'string', 'max:120'],
            'location_note' => [...$s, 'nullable', 'string', 'max:255'],
            'capacity' => [...$s, 'required', 'numeric', 'gt:0', 'max:100000'],
            'manufacturer' => [...$s, 'nullable', 'string', 'max:80'],
            'model' => [...$s, 'nullable', 'string', 'max:80'],
            'serial_number' => [...$s, 'nullable', 'string', 'max:80'],
            'installed_at' => [...$s, 'nullable', 'date', 'before_or_equal:today'],
            'notes' => [...$s, 'nullable', 'string', 'max:2000'],
            // STEP 15: "no recent update" after this many hours (empty = the default).
            'update_limit_hours' => [...$s, 'nullable', 'integer', 'min:1', 'max:720'],
            'photo' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.smart_bins.max_photo_kb')],
            'remove_photo' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'latitude.between' => 'Pick a place inside Bangladesh.',
            'longitude.between' => 'Pick a place inside Bangladesh.',
            'capacity.gt' => 'The capacity must be more than 0 litres.',
            'bin_code.regex' => 'Use letters, numbers, - and _ only.',
        ];
    }
}
