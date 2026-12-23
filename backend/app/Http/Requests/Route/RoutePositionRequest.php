<?php

namespace App\Http\Requests\Route;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /collector/routes/{route}/position, from the collector's phone browser
 * (navigator.geolocation). Age, accuracy and the Bangladesh bounds are checked in
 * CollectorRouteService; consent must be true.
 */
class RoutePositionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'recorded_at' => ['required', 'date'],
            'consent' => ['accepted'],
        ];
    }
}
