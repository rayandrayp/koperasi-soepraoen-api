<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property int $sale_id
 * @property PaymentMethod $method
 * @property int $amount Bagian total yang dibayar dengan metode ini (tanpa kembalian).
 * @property int|null $cash_received
 * @property int|null $change_amount
 * @property string|null $reference
 * @property int|null $wallet_pay_token_id
 * @property int|null $pos_bill_id
 * @property int|null $payment_id Pembayaran QRIS lewat gateway.
 * @property Carbon $created_at
 */
class SalePayment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Pembayaran tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Pembayaran tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'amount' => 'integer',
            'cash_received' => 'integer',
            'change_amount' => 'integer',
        ];
    }
}
