<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class PayoffLoanRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Nominal pelunasan yang ditampilkan (`total` dari payoff-quote). Ditolak bila sudah berubah. */
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
        ];
    }
}
