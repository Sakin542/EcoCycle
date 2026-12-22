<?php

namespace App\Http\Requests;

use App\Enums\AddressType;
use App\Http\Requests\Concerns\ValidatesBangladeshAddress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * New address for the signed-in user. A user_id in the body is ignored: the
 * owner is always the authenticated user (AddressService).
 */
class StoreAddressRequest extends FormRequest
{
    use ValidatesBangladeshAddress;

    public function authorize(): bool
    {
        return true; // Any signed-in user may save their own addresses.
    }

    protected function prepareForValidation(): void
    {
        $trim = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;

        $this->merge(collect($this->only(['label', 'upazila', 'area', 'street_address', 'postal_code']))
            ->map($trim)->all());
    }

    public function rules(): array
    {
        return self::fieldRules(required: true);
    }

    /** @return array<string, list<mixed>> */
    public static function fieldRules(bool $required): array
    {
        $req = $required ? 'required' : 'sometimes';

        return [
            'address_type' => [$req, Rule::enum(AddressType::class)],
            'label' => ['sometimes', 'nullable', 'string', 'max:50'],
            'division' => [$req, 'string', 'max:50'],
            'district' => [$req, 'string', 'max:60'],
            'upazila' => ['sometimes', 'nullable', 'string', 'max:60'],
            'area' => ['sometimes', 'nullable', 'string', 'max:100'],
            'street_address' => [$req, 'string', 'min:3', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'regex:/^\d{4}$/'],
            // Both coordinates or neither; stored as DECIMAL(10,7).
            'latitude' => ['sometimes', 'nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [fn (Validator $v) => $this->checkHierarchy($v)];
    }

    public function messages(): array
    {
        return [
            'postal_code.regex' => 'Postal codes in Bangladesh have 4 digits.',
            'latitude.between' => 'Latitude must be between -90 and 90.',
            'longitude.between' => 'Longitude must be between -180 and 180.',
            'latitude.required_with' => 'Provide both latitude and longitude, or neither.',
            'longitude.required_with' => 'Provide both latitude and longitude, or neither.',
        ];
    }
}
