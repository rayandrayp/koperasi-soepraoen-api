<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Http\Support\LocalDate;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Reconciliation array{
 *     wallet_count: int,
 *     total_balance: int,
 *     total_ledger: int,
 *     difference: int,
 *     mismatched_wallets: list<array{wallet_id: int, member_id: int, balance: int, ledger_total: int}>,
 *     date: string,
 *     day_totals: array<string, int>,
 * }
 */
class WalletService
{
    public function __construct(
        private readonly WalletLedger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Penyesuaian saldo oleh admin (tambah atau kurang) dengan alasan. Pengulangan dengan
     * Idempotency-Key yang sama dari admin yang sama mengembalikan mutasi lama.
     *
     * @return array{0: WalletTransaction, 1: bool} mutasi dan apakah ini hasil pengulangan
     */
    public function adjust(Wallet $wallet, int $amount, string $reason, User $admin, string $idempotencyKey): array
    {
        $existing = $this->findAdjustment($wallet, $amount, $reason, $admin, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        return DB::transaction(function () use ($wallet, $amount, $reason, $admin, $idempotencyKey) {
            Wallet::query()->whereKey($wallet->id)->lockForUpdate()->firstOrFail();

            $existing = $this->findAdjustment($wallet, $amount, $reason, $admin, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            $before = $wallet->refresh()->balance;
            $transaction = $this->ledger->record($wallet, WalletTransactionType::Adjustment, $amount, null, $reason, $idempotencyKey);

            $this->audit->record('wallet.adjusted', $wallet->member, ['balance' => $before], [
                'balance' => $transaction->balance_after,
                'amount' => $amount,
                'reason' => $reason,
                'wallet_transaction_id' => $transaction->id,
            ]);

            return [$transaction, false];
        });
    }

    /**
     * Rekonsiliasi: total cache saldo harus sama dengan total ledger, per dompet dan keseluruhan.
     * Disertai total mutasi per tipe pada satu hari (zona waktu toko).
     *
     * @return Reconciliation
     */
    public function reconcile(string $date): array
    {
        $ledgerTotals = DB::table('wallet_transactions')
            ->selectRaw('wallet_id, SUM(amount) AS total')
            ->groupBy('wallet_id');

        $mismatched = array_values(DB::table('wallets')
            ->leftJoinSub($ledgerTotals, 'ledger', 'ledger.wallet_id', '=', 'wallets.id')
            ->selectRaw('wallets.id AS wallet_id, wallets.member_id, wallets.balance, COALESCE(ledger.total, 0) AS ledger_total')
            ->whereRaw('wallets.balance <> COALESCE(ledger.total, 0)')
            ->orderBy('wallets.id')
            ->get()
            ->map(fn (object $row) => [
                'wallet_id' => (int) $row->wallet_id,
                'member_id' => (int) $row->member_id,
                'balance' => (int) $row->balance,
                'ledger_total' => (int) $row->ledger_total,
            ])
            ->all());

        $totalBalance = (int) DB::table('wallets')->sum('balance');
        $totalLedger = (int) DB::table('wallet_transactions')->sum('amount');

        $dayTotals = DB::table('wallet_transactions')
            ->whereBetween('created_at', [LocalDate::startOfDayUtc($date), LocalDate::endOfDayUtc($date)])
            ->selectRaw('type, SUM(amount) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        return [
            'wallet_count' => DB::table('wallets')->count(),
            'total_balance' => $totalBalance,
            'total_ledger' => $totalLedger,
            'difference' => $totalBalance - $totalLedger,
            'mismatched_wallets' => $mismatched,
            'date' => $date,
            'day_totals' => array_combine(
                array_map(fn (WalletTransactionType $type) => $type->value, WalletTransactionType::cases()),
                array_map(fn (WalletTransactionType $type) => (int) ($dayTotals[$type->value] ?? 0), WalletTransactionType::cases()),
            ),
        ];
    }

    private function findAdjustment(Wallet $wallet, int $amount, string $reason, User $admin, string $idempotencyKey): ?WalletTransaction
    {
        $transaction = WalletTransaction::query()->where('user_id', $admin->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($transaction === null) {
            return null;
        }

        if ($transaction->wallet_id !== $wallet->id || $transaction->amount !== $amount || $transaction->description !== $reason) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk penyesuaian lain.', 422);
        }

        return $transaction;
    }
}
