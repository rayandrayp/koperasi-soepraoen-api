<?php

namespace App\Services;

use App\Enums\SavingKind;
use App\Http\Support\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Saldo simpanan pada akhir suatu tanggal (WIB), dihitung dari ledger `savings_transactions`.
 */
class SavingsBalances
{
    /**
     * @param  list<int>  $memberIds
     * @return array<int, array{pokok: int, wajib: int, sukarela: int}> per member id; anggota tanpa mutasi bernilai 0
     */
    public function asOf(array $memberIds, string $date): array
    {
        $sums = $memberIds === [] ? collect() : DB::table('savings_transactions')
            ->join('savings_accounts', 'savings_accounts.id', '=', 'savings_transactions.savings_account_id')
            ->whereIn('savings_accounts.member_id', $memberIds)
            ->where('savings_transactions.created_at', '<=', LocalDate::endOfDayUtc($date))
            ->groupBy('savings_accounts.member_id', 'savings_transactions.kind')
            ->selectRaw('savings_accounts.member_id AS member_id, savings_transactions.kind AS kind, SUM(savings_transactions.amount) AS amount')
            ->get()
            ->mapWithKeys(fn (object $row) => [((array) $row)['member_id'].'|'.((array) $row)['kind'] => (int) ((array) $row)['amount']]);
        $amount = fn (int $memberId, SavingKind $kind) => (int) $sums->get("{$memberId}|{$kind->value}", 0);

        $balances = [];
        foreach ($memberIds as $memberId) {
            $balances[$memberId] = [
                'pokok' => $amount($memberId, SavingKind::Pokok),
                'wajib' => $amount($memberId, SavingKind::Wajib),
                'sukarela' => $amount($memberId, SavingKind::Sukarela),
            ];
        }

        return $balances;
    }
}
