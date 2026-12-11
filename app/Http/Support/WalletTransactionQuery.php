<?php

namespace App\Http\Support;

use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Daftar mutasi satu dompet dengan filter tipe dan tanggal (zona waktu toko).
 */
final class WalletTransactionQuery
{
    /**
     * @return LengthAwarePaginator<int, WalletTransaction>
     */
    public static function paginate(Wallet $wallet, ListWalletTransactionsRequest $request): LengthAwarePaginator
    {
        $query = WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        return ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request));
    }
}
