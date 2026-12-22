<?php

namespace App\Models;

use App\Enums\SaleReversalType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Void atau retur seluruh transaksi. Satu penjualan paling banyak satu pembalikan.
 *
 * @property int $id
 * @property int $sale_id
 * @property SaleReversalType $type
 * @property string $reason
 * @property int $cash_shift_id
 * @property int $cash_refunded
 * @property int $wallet_refunded
 * @property int $credit_cancelled Kredit belanja yang dibatalkan (tidak ada uang keluar).
 * @property int $qris_refunded_cash Porsi QRIS yang dikembalikan tunai dari kas shift pemroses.
 * @property int $requested_by
 * @property int $authorized_by
 * @property string $idempotency_key
 * @property Carbon $created_at
 * @property-read Sale $sale
 * @property-read User $requester
 * @property-read User $authorizer
 */
class SaleReversal extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Void/retur tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Void/retur tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => SaleReversalType::class,
            'cash_refunded' => 'integer',
            'wallet_refunded' => 'integer',
            'credit_cancelled' => 'integer',
            'qris_refunded_cash' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
