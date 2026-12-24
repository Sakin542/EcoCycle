<?php

namespace App\Http\Requests\RecyclingCenter;

use App\Http\Requests\Concerns\ValidatesBangladeshAddress;
use App\Models\RecyclingCenter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create, apply for or update a center (STEP 17, multipart). Its own location inside Bangladesh
 * (division › district › upazila checked against the same data as the dropdowns).
 */
class CenterRequest extends FormRequest
{
    use ValidatesBangladeshAddress;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $updating = $this->isMethod('put') || $this->isMethod('patch');
        $s = $updating ? ['sometimes'] : [];
        [$south, $west, $north, $east] = config('ecocycle.routes.bangladesh_bounds');

        return [
            'name' => [...$s, 'required', 'string', 'max:150'],
            'description' => [...$s, 'nullable', 'string', 'max:2000'],
            'registration_number' => [...$s, 'required', 'string', 'max:60'],
            'license_number' => [...$s, 'nullable', 'string', 'max:80'],
            'license_expires_on' => [...$s, 'nullable', 'date'],
            'contact_person' => [...$s, 'nullable', 'string', 'max:120'],
            'phone' => [...$s, 'required', 'string', 'max:30', 'regex:/^\+?[0-9 \-]{6,20}$/'],
            'email' => [...$s, 'nullable', 'email', 'max:255'],
            'website' => [...$s, 'nullable', 'url', 'max:255'],
            'division' => [...$s, 'required', 'string', 'max:60'],
            'district' => [...$s, 'required', 'string', 'max:60'],
            'upazila' => [...$s, 'nullable', 'string', 'max:60'],
            'area' => [...$s, 'nullable', 'string', 'max:120'],
            'street_address' => [...$s, 'required', 'string', 'max:255'],
            'latitude' => [...$s, 'required', 'numeric', "between:{$south},{$north}"],
            'longitude' => [...$s, 'required', 'numeric', "between:{$west},{$east}"],
            'processing_capacity' => [...$s, 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'storage_capacity_kg' => [...$s, 'nullable', 'numeric', 'min:0', 'max:100000000'],
            'manager_id' => ['nullable', 'integer', 'exists:users,id'],
            'photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.recycling_centers.max_photo_kb')],
            'license_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.recycling_centers.max_license_kb')],
        ];
    }

    public function messages(): array
    {
        return ['latitude.between' => 'The location must be inside Bangladesh.', 'longitude.between' => 'The location must be inside Bangladesh.'];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($this->hasAny(['division', 'district', 'upazila']) || ! $this->route('center')) {
                $center = $this->route('center');
                $this->checkHierarchy($v, $center instanceof RecyclingCenter ? ['division' => $center->division, 'district' => $center->district, 'upazila' => $center->upazila] : []);
            }
        }];
    }
}
