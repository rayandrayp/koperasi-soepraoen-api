<?php

namespace App\Http\Requests\Order;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListOrdersRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nomor pesanan (awalan), nomor anggota (tepat), atau nama anggota. Hanya untuk staf. */
            'q' => ['sometimes', 'string', 'max:50'],
            /** Status tersimpan; `pending_payment` yang lewat batas tampil sebagai `expired`. */
            'status' => ['sometimes', Rule::enum(OrderStatus::class)],
            'payment_method' => ['sometimes', Rule::enum(OrderPaymentMethod::class)],
            /** `true`: pesanan yang masih berjalan (`pending_payment` belum lewat batas, `paid`, `preparing`, `ready_for_pickup`); `false`: `completed`, `cancelled`, `expired`. */
            'active' => ['sometimes', 'boolean'],
            /** Pesanan milik satu anggota. Hanya untuk staf. */
            'member_id' => ['sometimes', 'integer'],
            /** Tanggal pesanan mulai (Y-m-d, zona waktu toko). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal pesanan sampai (Y-m-d, zona waktu toko). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['created_at', 'total', 'number']),
        ];
    }
}
