<?php

namespace App\Http\Requests\UsipaExport;

use Illuminate\Foundation\Http\FormRequest;

class UsipaLoansExportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode pencairan `YYYY-MM`. */
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            /** Hanya `xlsx`: template pinjaman USIPA memakai dua sheet. */
            'format' => ['sometimes', 'string', 'in:xlsx'],
        ];
    }
}
