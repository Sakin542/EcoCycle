<?php

namespace App\Http\Requests\WasteReport;

use App\Http\Requests\WasteReport\Concerns\WasteReportRules;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /waste-reports/{id}: the reporter edits a report that is still Submitted. Photos use their own endpoints. */
class UpdateWasteReportRequest extends FormRequest
{
    use WasteReportRules;

    public function authorize(): bool
    {
        return true; // WasteReportPolicy checks ownership in the controller.
    }

    public function rules(): array
    {
        $rules = $this->reportRules(partial: true);
        // Switching to a type that needs a category needs one.
        $rules['waste_category_id'][] = 'required_if:report_type,general,overflowing,roadside,public_area,uncollected';

        return $rules;
    }

    public function messages(): array
    {
        return $this->reportMessages() + ['waste_category_id.required_if' => 'Choose the type of waste.'];
    }
}
