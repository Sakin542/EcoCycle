<?php

namespace App\Http\Requests\User;

use App\Enums\UserStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexUsersRequest extends FormRequest
{
    /** Sortable columns; prefix with "-" for descending, e.g. ?sort=-created_at. */
    public const SORTABLE = ['name', 'email', 'created_at', 'last_login_at'];

    public function authorize(): bool
    {
        return true; // Route middleware checks users.view.
    }

    public function rules(): array
    {
        $sorts = collect(self::SORTABLE)->flatMap(fn ($c) => [$c, "-{$c}"])->all();

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', 'string', 'exists:roles,slug'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'sort' => ['nullable', Rule::in($sorts)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.config('ecocycle.pagination.max_per_page')],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
