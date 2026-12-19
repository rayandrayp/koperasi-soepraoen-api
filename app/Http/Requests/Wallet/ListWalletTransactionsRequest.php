<?php

namespace App\Http\Requests\Wallet;

use App\Enums\WalletTransactionType;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListWalletTransactionsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(WalletTransactionType::class)],
            /** Tanggal mulai (Y-m-d, zona waktu toko). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal sampai (Y-m-d, zona waktu toko). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['created_at']),
        ];
    }
}
