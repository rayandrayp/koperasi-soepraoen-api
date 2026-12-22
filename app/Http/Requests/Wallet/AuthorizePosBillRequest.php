<?php

namespace App\Http\Requests\Wallet;

use App\Validation\WalletRules;
use Illuminate\Foundation\Http\FormRequest;

class AuthorizePosBillRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pin' => ['required', ...WalletRules::PIN],
            /** Tenor kredit (bulan) dari `credit.options`; wajib untuk tagihan `credit`, diabaikan untuk `wallet`. */
            'tenor' => ['sometimes', 'integer', 'min:1', 'max:60'],
        ];
    }
}
