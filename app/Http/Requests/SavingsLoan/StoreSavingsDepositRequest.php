<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class StoreSavingsDepositRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Nominal setoran sukarela (rupiah). */
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
            /** Kosong = "Setoran tunai di kantor koperasi". */
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
