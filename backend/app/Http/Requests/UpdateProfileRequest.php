<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's own profile: name, phone and profile image.
 * Email, role, permissions and status are not accepted here: any such keys
 * are ignored (validated() only returns the fields below).
 *
 * Image uploads need multipart/form-data. HTML and most HTTP clients can't send
 * files with PUT, so send POST with _method=PUT (Laravel method spoofing).
 */
class UpdateProfileRequest extends FormRequest
{
    use NormalizesPhone;

    /** 2 MB, plenty for a profile photo. */
    public const MAX_IMAGE_KB = 2048;

    public function authorize(): bool
    {
        return true; // Route middleware checks profile.manage.
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->name)) {
            $this->merge(['name' => trim($this->name)]);
        }
        $this->normalizePhone();
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'required', 'string', 'regex:'.self::PHONE_REGEX,
                Rule::unique('users', 'phone')->ignore($this->user()->id)],
            // `image` rejects SVG (it can carry scripts); mimes checks the real file content.
            'profile_image' => ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp',
                'max:'.self::MAX_IMAGE_KB, 'dimensions:min_width=64,min_height=64,max_width=4096,max_height=4096'],
            'remove_profile_image' => ['sometimes', 'boolean', 'prohibits:profile_image'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.unique' => 'An account with this phone number already exists.',
            'phone.regex' => 'Enter a valid phone number (7 to 15 digits, optionally starting with +).',
            'profile_image.mimes' => 'Upload a JPG, PNG or WebP image.',
            'profile_image.max' => 'The image must be 2 MB or smaller.',
            'profile_image.dimensions' => 'The image must be between 64×64 and 4096×4096 pixels.',
        ];
    }
}
