<?php

namespace App\Http\Requests\SavingsLoanPosting;

use Illuminate\Foundation\Http\FormRequest;

class PostingDocumentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `xlsx` (Excel rapi siap kirim/cetak), `pdf` (A4 dengan kop dan tanda tangan), atau `csv`. */
            'format' => ['required', 'string', 'in:csv,xlsx,pdf'],
        ];
    }
}
