<?php

namespace App\Http\Requests\WasteReport;

/** GET /admin/waste-reports: adds the assignee filter; search also matches reporter name and email. */
class IndexManagedWasteReportsRequest extends IndexWasteReportsRequest
{
    public function rules(): array
    {
        return parent::rules() + ['assigned_to' => ['nullable', 'integer', 'min:1']];
    }
}
