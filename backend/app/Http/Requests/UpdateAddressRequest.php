<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesBangladeshAddress;
use App\Models\Address;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Partial update of an address the user owns (ownership checked by AddressPolicy). */
class UpdateAddressRequest extends FormRequest
{
    use ValidatesBangladeshAddress;

    public function authorize(): bool
    {
        return true; // AddressPolicy::update runs in the controller.
    }

    protected function prepareForValidation(): void
    {
        $trim = fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;

        $this->merge(collect($this->only(['label', 'upazila', 'area', 'street_address', 'postal_code']))
            ->map($trim)->all());
    }

    public function rules(): array
    {
        return StoreAddressRequest::fieldRules(required: false);
    }

    public function after(): array
    {
        return [function (Validator $v) {
            /** @var Address|null $address */
            $address = $this->route('address');

            // Changing the division/district without sending an upazila clears the
            // old upazila (AddressService), so don't validate the old one against it.
            $current = $address?->only(['division', 'district', 'upazila']) ?? [];
            if ($this->hasAny(['division', 'district']) && ! $this->has('upazila')) {
                $current['upazila'] = null;
            }

            $this->checkHierarchy($v, $current);
        }];
    }

    public function messages(): array
    {
        return (new StoreAddressRequest)->messages();
    }
}
