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
            /** Pesanan bayar di toko yang sedang dibayar: hanya anggota pemesan yang bisa menyetujui (`PAY_CODE_NOT_OWNER`). */
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
        ];
    }
}
