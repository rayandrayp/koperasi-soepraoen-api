<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Satu-satunya jalur pengubah saldo: menulis baris wallet_transactions dan memperbarui
 * cache wallets.balance dalam transaksi yang sama, di bawah kunci baris dompet.
 */
class WalletLedger
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function record(
        Wallet $wallet,
        WalletTransactionType $type,
        int $amount,
        ?Model $reference = null,
        ?string $description = null,
        ?string $idempotencyKey = null,
    ): WalletTransaction {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Mutasi saldo harus di dalam transaksi database.');
        }

        if ($amount === 0) {
            throw new LogicException('Jumlah mutasi saldo tidak boleh nol.');
        }

        if ($amount < 0 && ! in_array($type, [WalletTransactionType::Purchase, WalletTransactionType::Adjustment], true)) {
            throw new LogicException("Mutasi {$type->value} tidak boleh mengurangi saldo.");
        }

        if ($amount > 0 && $type === WalletTransactionType::Purchase) {
            throw new LogicException('Pembelian tidak boleh menambah saldo.');
        }

        /** @var Wallet $locked */
        $locked = Wallet::query()->whereKey($wallet->getKey())->lockForUpdate()->firstOrFail();
        $balanceAfter = $locked->balance + $amount;

        if ($balanceAfter < 0) {
            throw new BusinessException(ErrorCode::WalletInsufficient, 'Saldo anggota tidak cukup.', 409);
        }

        $locked->forceFill(['balance' => $balanceAfter])->save();
        $wallet->setRawAttributes($locked->getAttributes(), true);

        $actorId = $this->auth->guard()->id();

        return WalletTransaction::create([
            'wallet_id' => $locked->id,
            'type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'reference_type' => $reference?->getMorphClass(),
            'reference_id' => $reference?->getKey(),
            'description' => $description,
            'idempotency_key' => $idempotencyKey,
            'user_id' => is_int($actorId) ? $actorId : null,
        ]);
    }
}
