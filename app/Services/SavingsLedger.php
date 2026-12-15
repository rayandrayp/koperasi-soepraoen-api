<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Exceptions\BusinessException;
use App\Models\SavingsAccount;
use App\Models\SavingsTransaction;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Satu-satunya jalur pengubah simpanan: menulis baris savings_transactions dan memperbarui
 * cache saldo per jenis dalam transaksi yang sama, di bawah kunci baris rekening.
 * Simpanan tidak pernah menyentuh saldo belanja (wallets).
 */
class SavingsLedger
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function record(
        SavingsAccount $account,
        SavingKind $kind,
        SavingsTransactionType $type,
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
        ?SavingsTransaction $reversed = null,
        ?string $number = null,
    ): SavingsTransaction {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Mutasi simpanan harus di dalam transaksi database.');
        }

        if ($type === SavingsTransactionType::Reversal ? $amount >= 0 || $reversed === null : $amount <= 0) {
            throw new LogicException("Mutasi simpanan {$type->value} dengan jumlah {$amount} tidak sah.");
        }

        /** @var SavingsAccount $locked */
        $locked = SavingsAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
        $balanceAfter = $locked->balance($kind) + $amount;

        if ($balanceAfter < 0) {
            throw new BusinessException(ErrorCode::SavingsInsufficient, 'Simpanan anggota tidak cukup untuk koreksi ini.', 409);
        }

        $locked->forceFill([$kind->column() => $balanceAfter])->save();
        $account->setRawAttributes($locked->getAttributes(), true);

        $actorId = $this->auth->guard()->id();

        return SavingsTransaction::create([
            'savings_account_id' => $locked->id,
            'kind' => $kind,
            'type' => $type,
            'number' => $number,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'description' => $description,
            'reversed_transaction_id' => $reversed?->id,
            'idempotency_key' => $idempotencyKey,
            'user_id' => is_int($actorId) ? $actorId : null,
        ]);
    }
}
