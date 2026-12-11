<?php

namespace App\Models;

use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Pesanan online anggota (ambil di toko). Status hanya diubah lewat OrderService.
 *
 * @property int $id
 * @property string $number
 * @property int $member_id
 * @property OrderPaymentMethod $payment_method
 * @property OrderStatus $status
 * @property int $total
 * @property string $pickup_code
 * @property Carbon|null $reservation_expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int $wallet_refunded
 * @property int $qris_refunded_cash
 * @property int|null $refund_cash_shift_id
 * @property string $idempotency_key
 * @property string $request_hash
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 * @property-read Collection<int, OrderItem> $items
 * @property-read Collection<int, OrderStatusHistory> $histories
 * @property-read Sale|null $sale
 * @property-read Payment|null $payment
 * @property-read User|null $canceller
 */
class Order extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['request_hash'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Pesanan tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_method' => OrderPaymentMethod::class,
            'status' => OrderStatus::class,
            'total' => 'integer',
            'reservation_expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'wallet_refunded' => 'integer',
            'qris_refunded_cash' => 'integer',
        ];
    }

    /**
     * Pesanan menunggu pembayaran yang lewat batas waktunya dianggap `expired` walau belum ditandai.
     */
    public function effectiveStatus(): OrderStatus
    {
        return $this->status === OrderStatus::PendingPayment && $this->reservation_expires_at?->isPast() === true
            ? OrderStatus::Expired
            : $this->status;
    }

    /**
     * Mengubah status dan mencatat riwayatnya. Panggil di dalam transaksi dengan baris pesanan terkunci.
     *
     * @param  array<string, mixed>  $attributes  kolom lain yang ikut diperbarui
     */
    public function transitionTo(OrderStatus $status, ?string $note = null, ?int $userId = null, array $attributes = []): void
    {
        $this->update(['status' => $status, ...$attributes]);

        $this->histories()->create(['status' => $status, 'note' => $note, 'user_id' => $userId]);
    }

    /**
     * Pesanan yang reservasi stoknya masih aktif.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeReserving(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->whereIn('orders.status', [OrderStatus::Paid->value, OrderStatus::Preparing->value, OrderStatus::ReadyForPickup->value])
            ->orWhere(fn (Builder $q) => $q
                ->where('orders.status', OrderStatus::PendingPayment->value)
                ->where('orders.reservation_expires_at', '>', now())));
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<OrderStatusHistory, $this>
     */
    public function histories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * @return HasOne<Sale, $this>
     */
    public function sale(): HasOne
    {
        return $this->hasOne(Sale::class);
    }

    /**
     * Pembayaran QRIS terakhir untuk pesanan ini.
     *
     * @return MorphOne<Payment, $this>
     */
    public function payment(): MorphOne
    {
        return $this->morphOne(Payment::class, 'payable')->latestOfMany();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
