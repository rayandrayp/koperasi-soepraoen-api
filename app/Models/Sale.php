<?php

namespace App\Models;

use App\Enums\DiscountType;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Penjualan. Final saat disimpan; satu-satunya perubahan yang boleh adalah status
 * `completed` menjadi `voided`/`returned` lewat SaleReversalService.
 *
 * @property int $id
 * @property string $number
 * @property int|null $cash_shift_id Kosong hanya untuk pesanan online yang dibayar sebelum diserahkan.
 * @property int $cashier_id
 * @property int|null $member_id
 * @property int|null $order_id
 * @property SaleSource $source
 * @property SaleStatus $status
 * @property int $subtotal
 * @property DiscountType|null $discount_type
 * @property int|null $discount_value
 * @property int $discount_amount
 * @property int $total
 * @property int|null $discount_authorized_by
 * @property string $idempotency_key
 * @property string $request_hash
 * @property Carbon $completed_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read CashShift|null $shift
 * @property-read User $cashier
 * @property-read Member|null $member
 * @property-read User|null $discountAuthorizer
 * @property-read Collection<int, SaleItem> $items
 * @property-read Collection<int, SalePayment> $payments
 * @property-read SaleReversal|null $reversal
 * @property-read StoreCredit|null $storeCredit
 * @property-read Order|null $order
 */
class Sale extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['request_hash'];

    protected static function booted(): void
    {
        static::updating(function (Sale $sale) {
            if (array_diff(array_keys($sale->getDirty()), ['status', 'updated_at']) !== []) {
                throw new LogicException('Penjualan tidak boleh diubah selain statusnya.');
            }
        });
        static::deleting(fn () => throw new LogicException('Penjualan tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => SaleSource::class,
            'status' => SaleStatus::class,
            'subtotal' => 'integer',
            'discount_type' => DiscountType::class,
            'discount_value' => 'integer',
            'discount_amount' => 'integer',
            'total' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CashShift, $this>
     */
    public function shift(): BelongsTo
    {
        return $this->belongsTo(CashShift::class, 'cash_shift_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cashier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function discountAuthorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discount_authorized_by');
    }

    /**
     * @return HasMany<SaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('id');
    }

    /**
     * @return HasMany<SalePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class)->orderBy('id');
    }

    /**
     * @return HasOne<SaleReversal, $this>
     */
    public function reversal(): HasOne
    {
        return $this->hasOne(SaleReversal::class);
    }

    /**
     * @return HasOne<StoreCredit, $this>
     */
    public function storeCredit(): HasOne
    {
        return $this->hasOne(StoreCredit::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
