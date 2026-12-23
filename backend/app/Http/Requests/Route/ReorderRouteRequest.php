<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /admin/collection-routes/{route}/reorder: every stop id once, in the new order. */
class ReorderRouteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'stop_ids' => ['required', 'array', 'min:1', 'max:'.(int) config('ecocycle.routes.max_stops')],
            'stop_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }
}
