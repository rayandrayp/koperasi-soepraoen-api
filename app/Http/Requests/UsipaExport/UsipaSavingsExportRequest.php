<?php

namespace App\Http\Requests\UsipaExport;

use Illuminate\Foundation\Http\FormRequest;

class UsipaSavingsExportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode setoran `YYYY-MM`. */
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            /** `xlsx` (bawaan) atau `csv`. */
            'format' => ['sometimes', 'string', 'in:xlsx,csv'],
        ];
    }
}
