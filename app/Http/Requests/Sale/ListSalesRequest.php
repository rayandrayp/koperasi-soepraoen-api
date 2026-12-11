<?php

namespace App\Http\Requests\Sale;

use App\Enums\SaleStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSalesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nomor struk (awalan), mis. `TRX-20261210`. */
            'q' => ['sometimes', 'string', 'max:30'],
            'status' => ['sometimes', Rule::enum(SaleStatus::class)],
            'cashier_id' => ['sometimes', 'integer'],
            'cash_shift_id' => ['sometimes', 'integer'],
            /** Penjualan atas nama anggota: yang dibayar dengan saldo anggota itu atau berasal dari pesanan onlinenya. Penjualan tunai/QRIS tanpa saldo tidak punya anggota. */
            'member_id' => ['sometimes', 'integer'],
            /** Tanggal transaksi mulai (Y-m-d, zona waktu toko). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal transaksi sampai (Y-m-d, zona waktu toko). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...ListQuery::rules(['completed_at', 'total', 'number']),
        ];
    }
}
