<?php

namespace App\Http\Requests\SavingsLoan;

use App\Enums\DisbursementMethod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApproveLoanRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cara dana dicairkan ke anggota (dicatat saja; sistem tidak mentransfer dana). */
            'disbursement_method' => ['required', Rule::enum(DisbursementMethod::class)],
            /** Mis. nomor bukti transfer. */
            'disbursement_reference' => ['nullable', 'string', 'max:100'],
        ];
    }
}
