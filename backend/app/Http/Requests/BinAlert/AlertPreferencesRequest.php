<?php

namespace App\Http\Requests\BinAlert;

use App\Enums\BinAlertType;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /admin/smart-bin-alerts/preferences: { preferences: { full: { in_app, email }, … } }. */
class AlertPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = ['preferences' => ['required', 'array']];
        foreach (BinAlertType::values() as $t) {
            $rules["preferences.{$t}"] = ['nullable', 'array'];
            $rules["preferences.{$t}.in_app"] = ['nullable', 'boolean'];
            $rules["preferences.{$t}.email"] = ['nullable', 'boolean'];
        }

        return $rules;
    }
}
