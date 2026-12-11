<?php

namespace App\Http\Requests\SavingsLoanPosting;

use Illuminate\Foundation\Http\FormRequest;

class StoreSavingsLoanPostingRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode `YYYY-MM`; harus periode berikutnya (lihat `GET /savings-loan-postings/next`). */
            'period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ];
    }
}
