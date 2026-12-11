<?php

namespace App\Models;

use App\Enums\WalletTransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Baris ledger saldo: hanya boleh ditambah. Koreksi = baris baru.
 *
 * @property int $id
 * @property int $wallet_id
 * @property WalletTransactionType $type
 * @property int $amount
 * @property int $balance_after
 * @property string|null $reference_type
 * @property int|null $reference_id
 * @property string|null $description
 * @property string|null $idempotency_key
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property-read Wallet $wallet
 * @property-read Model|null $reference
 * @property-read User|null $user
 */
class WalletTransaction extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'opening_wallet_id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Mutasi saldo tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Mutasi saldo tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WalletTransactionType::class,
            'amount' => 'integer',
            'balance_after' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Wallet, $this>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    /**
     * Dokumen sumber: sale, sale_reversal, import_batch, atau null (penyesuaian).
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
