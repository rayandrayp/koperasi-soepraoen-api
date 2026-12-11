<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Pembayaran lewat payment gateway (QRIS). Status hanya berubah dari respons gateway.
 *
 * @property int $id
 * @property string $order_id
 * @property string $provider
 * @property string $payable_type
 * @property int $payable_id
 * @property int $user_id
 * @property int $amount
 * @property PaymentStatus $status
 * @property string|null $gateway_reference
 * @property string|null $gateway_status
 * @property string|null $qr_string
 * @property string|null $qr_url
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $closed_at
 * @property Carbon|null $last_synced_at
 * @property int|null $sale_id
 * @property string $idempotency_key
 * @property array<string, mixed>|null $raw_response
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read CashShift|Order $payable
 * @property-read User $user
 * @property-read Sale|null $sale
 */
class Payment extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Pembayaran gateway tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'status' => PaymentStatus::class,
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'raw_response' => 'array',
        ];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function payable(): MorphTo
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

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
