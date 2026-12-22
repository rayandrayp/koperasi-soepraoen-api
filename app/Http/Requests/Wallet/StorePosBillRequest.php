<?php

namespace App\Http\Requests\Wallet;

use App\Enums\PosBillType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'order_id' => ['nullable', 'integer', 'exists:orders,id', 'prohibited_if:type,credit'],
            /** `wallet` (bawaan): dibayar dengan saldo. `credit`: kredit belanja potong gaji; anggota memilih tenor saat menyetujui. */
            'type' => ['sometimes', Rule::enum(PosBillType::class)],
        ];
    }
}
