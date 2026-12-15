<?php

namespace App\Models;

use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Baris ledger simpanan: hanya boleh ditambah. Koreksi = baris `reversal`.
 *
 * @property int $id
 * @property int $savings_account_id
 * @property SavingKind $kind
 * @property SavingsTransactionType $type
 * @property string|null $number nomor bukti setoran sukarela tunai
 * @property int $amount
 * @property int $balance_after
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property string|null $description
 * @property int|null $reversed_transaction_id
 * @property string|null $idempotency_key
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property-read SavingsAccount $account
 * @property-read SavingsTransaction|null $reversal
 * @property-read User|null $user
 */
class SavingsTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'opening_account_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Mutasi simpanan tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Mutasi simpanan tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SavingKind::class,
            'type' => SavingsTransactionType::class,
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SavingsAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(SavingsAccount::class, 'savings_account_id');
    }

    /**
     * Baris pembalik untuk mutasi ini, bila sudah dikoreksi.
     *
     * @return HasOne<SavingsTransaction, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(SavingsTransaction::class, 'reversed_transaction_id');
    }

    /**
     * Dokumen sumber: import_batch (saldo awal) atau null.
     *
     * @return MorphTo<Model, $this>
     */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
