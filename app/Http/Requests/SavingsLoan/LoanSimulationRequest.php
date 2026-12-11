<?php

namespace App\Http\Requests\SavingsLoan;

use Illuminate\Foundation\Http\FormRequest;

class LoanSimulationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'tenor' => ['required', 'integer', 'min:1', 'max:120'],
        ];
    }
}
