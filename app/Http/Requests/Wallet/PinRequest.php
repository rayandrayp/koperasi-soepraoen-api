<?php

namespace App\Http\Requests\Wallet;

use App\Validation\WalletRules;
use Illuminate\Foundation\Http\FormRequest;

class PinRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'pin' => ['required', ...WalletRules::PIN],
        ];
    }
}
