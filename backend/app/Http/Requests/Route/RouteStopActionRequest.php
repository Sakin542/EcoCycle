<?php

namespace App\Http\Requests\Route;

use App\Models\CollectionRouteStop;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /collector/routes/{route}/stops/{stop}: one stop button. collected / partial use the
 * STEP 11 rules (weight in kg and a proof photo, multipart); skip needs a reason. A bin stop
 * (STEP 16) needs only the photo when emptied.
 */
class RouteStopActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $collect = in_array($this->input('action'), ['collected', 'partial'], true);
        // STEP 16: emptying a bin stop needs the photo; the weight is optional.
        $stop = $this->route('stop');
        $bin = CollectionRouteStop::query()->whereKey(is_object($stop) ? $stop->getKey() : $stop)->where('stop_type', 'bin')->exists();

        return [
            'action' => ['required', 'in:on_my_way,arrived,collected,partial,skip'],
            'reason' => ['nullable', 'required_if:action,skip', 'string', 'max:255'],
            'actual_weight' => [$collect && ! $bin ? 'required' : 'nullable', 'numeric', 'min:0.1', 'max:20000'],
            'actual_quantity' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'failure_reason' => ['nullable', 'required_if:action,partial', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'photo' => [$collect ? 'required' : 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.(int) config('ecocycle.cleanup.max_photo_kb')],
        ];
    }
}
