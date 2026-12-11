<?php

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

class StorePosBillRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Sisa tagihan penjualan yang sedang dibayar (rupiah). */
            'amount' => ['required', 'integer', 'min:1', 'max:1000000000'],
        ];
    }
}
