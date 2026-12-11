<?php

namespace App\Http\Requests\Wallet;

use App\Validation\WalletRules;
use Illuminate\Foundation\Http\FormRequest;

class ChangePinRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** PIN lama; wajib bila PIN sudah pernah dibuat. */
            'current_pin' => ['nullable', ...WalletRules::PIN],
            /** PIN baru 6 digit, bukan angka sama semua atau berurutan. */
            'pin' => WalletRules::newPin(),
        ];
    }
}
