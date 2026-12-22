<?php

namespace App\Http\Requests\Report;

use Illuminate\Validation\Rule;

class StoreCreditCustomerReportRequest extends StoreCreditReportRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** `current` (lancar), `overdue` (menunggak), atau `paid_off` (lunas). */
            'status' => ['sometimes', Rule::in(['current', 'overdue', 'paid_off'])],
        ];
    }
}
