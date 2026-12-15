<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Simpanan anggota: pokok saat pendaftaran, setoran sukarela di kantor koperasi, dan koreksi.
 * Tidak ada penarikan simpanan.
 *
 * @phpstan-type Reconciliation array{account_count: int, total_balance: int, total_ledger: int, difference: int, mismatched_accounts: list<array{savings_account_id: int, member_id: int, kind: string, balance: int, ledger_total: int}>}
 */
class SavingsService
{
    /** Nomor bukti setoran sukarela: `SKR-YYYYMMDD-NNNN` (urutan harian, zona waktu toko). */
    public const DEPOSIT_NUMBER_PREFIX = 'SKR';

    public function __construct(
        private readonly SavingsLedger $ledger,
        private readonly AuditLogger $audit,
        private readonly NumberSequence $numbers,
    ) {}

    /**
     * Simpanan pokok anggota baru (dibayar saat pendaftaran). Tidak dicatat bila nominal di konfigurasi 0.
     */
    public function recordRegistrationPrincipal(Member $member): ?SavingsTransaction
    {
        $amount = (int) config('koperasi.savings_loan.principal_amount');
        if ($amount <= 0) {
            return null;
        }

        return $this->ledger->record(
            $member->savingsAccount,
            SavingKind::Pokok,
            SavingsTransactionType::Deposit,
            $amount,
            null,
            'Simpanan pokok (pendaftaran anggota)',
        );
    }

    /**
     * Setoran simpanan sukarela tunai di kantor koperasi. Pengulangan dengan Idempotency-Key
     * yang sama dari admin yang sama mengembalikan mutasi lama.
     *
     * @return array{0: SavingsTransaction, 1: bool} mutasi dan apakah ini hasil pengulangan
     */
    public function deposit(Member $member, int $amount, ?string $note, User $admin, string $idempotencyKey): array
    {
        $description = $note ?? 'Setoran tunai di kantor koperasi';
        $account = $member->savingsAccount;

        $existing = $this->findDeposit($account, $amount, $description, $admin, $idempotencyKey);
        if ($existing !== null) {
            return [$existing, true];
        }

        $sequence = $this->numbers->daily(self::DEPOSIT_NUMBER_PREFIX);

        return DB::transaction(function () use ($member, $account, $amount, $description, $admin, $idempotencyKey, $sequence) {
            SavingsAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();

            $existing = $this->findDeposit($account, $amount, $description, $admin, $idempotencyKey);
            if ($existing !== null) {
                return [$existing, true];
            }

            $transaction = $this->ledger->record(
                $account,
                SavingKind::Sukarela,
                SavingsTransactionType::Deposit,
                $amount,
                description: $description,
                idempotencyKey: $idempotencyKey,
                number: $this->numbers->nextDaily($sequence),
            );

            $this->audit->record('savings.deposited', $member, null, [
                'kind' => SavingKind::Sukarela->value,
                'amount' => $amount,
                'balance' => $transaction->balance_after,
                'savings_transaction_id' => $transaction->id,
                'number' => $transaction->number,
            ]);

            return [$transaction, false];
        });
    }

    /**
     * Membalik mutasi setoran/saldo awal yang salah catat. Satu mutasi hanya dapat dibalik sekali.
     */
    public function reverse(SavingsTransaction $transaction, string $reason): SavingsTransaction
    {
        if ($transaction->type === SavingsTransactionType::Reversal) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Mutasi koreksi tidak dapat dibalik.', 422);
        }

        return DB::transaction(function () use ($transaction, $reason) {
            /** @var SavingsAccount $account */
            $account = SavingsAccount::query()->with('member')->whereKey($transaction->savings_account_id)->lockForUpdate()->firstOrFail();

            if (SavingsTransaction::query()->where('reversed_transaction_id', $transaction->id)->exists()) {
                throw new BusinessException(ErrorCode::SavingsAlreadyReversed, 'Mutasi ini sudah dikoreksi.', 409);
            }

            $reversal = $this->ledger->record(
                $account,
                $transaction->kind,
                SavingsTransactionType::Reversal,
                -$transaction->amount,
                null,
                $reason,
                null,
                $transaction,
            );

            $this->audit->record('savings.reversed', $account->member, [
                'savings_transaction_id' => $transaction->id,
                'amount' => $transaction->amount,
            ], [
                'kind' => $transaction->kind->value,
                'amount' => $reversal->amount,
                'balance' => $reversal->balance_after,
                'reason' => $reason,
                'savings_transaction_id' => $reversal->id,
            ]);

            return $reversal;
        });
    }

    /**
     * Rekonsiliasi: cache saldo per jenis harus sama dengan total ledger.
     *
     * @return Reconciliation
     */
    public function reconcile(): array
    {
        $ledger = DB::table('savings_transactions')
            ->selectRaw('savings_account_id, kind, SUM(amount) AS total')
            ->groupBy('savings_account_id', 'kind')
            ->get()
            ->groupBy('savings_account_id');

        $mismatched = [];
        $totalBalance = 0;
        $accounts = DB::table('savings_accounts')->orderBy('id')->get();

        foreach ($accounts as $account) {
            foreach (SavingKind::cases() as $kind) {
                $balance = (int) $account->{$kind->column()};
                $totalBalance += $balance;
                $ledgerTotal = (int) ($ledger->get($account->id)?->firstWhere('kind', $kind->value)->total ?? 0);

                if ($balance !== $ledgerTotal) {
                    $mismatched[] = [
                        'savings_account_id' => (int) $account->id,
                        'member_id' => (int) $account->member_id,
                        'kind' => $kind->value,
                        'balance' => $balance,
                        'ledger_total' => $ledgerTotal,
                    ];
                }
            }
        }

        $totalLedger = (int) DB::table('savings_transactions')->sum('amount');

        return [
            'account_count' => $accounts->count(),
            'total_balance' => $totalBalance,
            'total_ledger' => $totalLedger,
            'difference' => $totalBalance - $totalLedger,
            'mismatched_accounts' => $mismatched,
        ];
    }

    private function findDeposit(SavingsAccount $account, int $amount, string $description, User $admin, string $idempotencyKey): ?SavingsTransaction
    {
        $transaction = SavingsTransaction::query()->where('user_id', $admin->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($transaction === null) {
            return null;
        }

        if ($transaction->savings_account_id !== $account->id || $transaction->amount !== $amount || $transaction->description !== $description) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk setoran lain.', 422);
        }

        return $transaction;
    }
}
