<?php

namespace App\Http\Support;

use App\Enums\WalletTransactionType;
use App\Http\Requests\Wallet\ListWalletTransactionsRequest;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Models\Member;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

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
        return self::query($wallet, $request)->paginate(ListQuery::perPage($request));
    }

    /**
     * Mutasi saldo satu anggota siap unduh (CSV/Excel/PDF), dengan filter yang sama seperti daftar.
     */
    public static function report(Member $member, ListWalletTransactionsRequest $request, string $csvFilename): Report
    {
        $wallet = $member->wallet;

        return Report::make('Mutasi Saldo '.$member->member_number.' '.$member->name, $csvFilename)
            ->signer(ReportExport::boardTitle())
            ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
            ->filter('Tipe', $request->filled('type') ? Labels::value(WalletTransactionType::class, $request->string('type')->value()) : null)
            ->summary('Saldo saat ini', $wallet->balance)
            ->table('Mutasi saldo', [
                Column::dateTime('waktu', 'Waktu', fn (WalletTransaction $t) => $t->created_at),
                Column::text('tipe', 'Tipe', fn (WalletTransaction $t) => $t->type)->width(20),
                Column::money('jumlah', 'Jumlah', fn (WalletTransaction $t) => $t->amount)->withTotal(),
                Column::money('saldo_setelah', 'Saldo setelah', fn (WalletTransaction $t) => $t->balance_after),
                Column::text('keterangan', 'Keterangan', fn (WalletTransaction $t) => $t->description)->width(38)->wrap(),
            ], self::query($wallet, $request))
            ->note('Jumlah positif = saldo masuk, negatif = saldo keluar.')
            ->portrait();
    }

    /**
     * @return Builder<WalletTransaction>
     */
    public static function query(Wallet $wallet, ListWalletTransactionsRequest $request): Builder
    {
        $query = WalletTransaction::query()
            ->where('wallet_id', $wallet->id)
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        return ListQuery::sort($query, $request, '-created_at');
    }
}
