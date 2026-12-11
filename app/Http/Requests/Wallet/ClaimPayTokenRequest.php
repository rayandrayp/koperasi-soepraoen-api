<?php

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

class ClaimPayTokenRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Kode bayar 12 digit dari aplikasi anggota. */
            'code' => ['required', 'string', 'digits:12'],
            /** Sisa tagihan penjualan yang sedang dibayar (rupiah). Saldo yang dipakai = min(saldo, sisa tagihan). */
            'amount_due' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ];
    }
}
