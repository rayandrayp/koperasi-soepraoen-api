<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreLoanRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Nominal pinjaman (rupiah), antara minimum dan plafon anggota. */
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            /** Jangka waktu (bulan), salah satu dari `GET /loan-rules` → `tenors`. */
            'tenor' => ['required', 'integer', 'min:1', 'max:120'],
            'purpose' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
