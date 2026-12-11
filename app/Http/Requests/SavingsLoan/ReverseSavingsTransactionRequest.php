<?php

namespace App\Http\Requests\SavingsLoan;

use Illuminate\Foundation\Http\FormRequest;

class ReverseSavingsTransactionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }
}
