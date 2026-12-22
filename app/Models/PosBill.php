<?php

namespace App\Models;

use App\Enums\PosBillStatus;
use App\Enums\PosBillType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * QR tagihan kasir yang dipindai anggota lalu disetujui dengan PIN.
 *
 * @property int $id
 * @property string $code
 * @property PosBillType $type
 * @property int $cashier_id
 * @property int $cash_shift_id
 * @property int $amount
 * @property int|null $order_id
 * @property Carbon $expires_at
 * @property PosBillStatus $status
 * @property int|null $member_id
 * @property int|null $wallet_amount
 * @property int|null $credit_amount nominal kredit yang disetujui anggota (tagihan `credit`)
 * @property int|null $credit_tenor tenor pilihan anggota (bulan)
 * @property Carbon|null $authorized_at
 * @property Carbon|null $authorization_expires_at
 * @property int|null $sale_id
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $cashier
 * @property-read Member|null $member
 * @property-read Sale|null $sale
 * @property-read Order|null $order
 */
class PosBill extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'expires_at' => 'datetime',
            'status' => PosBillStatus::class,
            'type' => PosBillType::class,
            'credit_amount' => 'integer',
            'credit_tenor' => 'integer',
            'wallet_amount' => 'integer',
            'authorized_at' => 'datetime',
            'authorization_expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Tagihan menunggu yang lewat waktu, atau persetujuan yang tidak difinalisasi tepat waktu, dianggap `expired`.
     */
    public function effectiveStatus(): PosBillStatus
    {
        return match ($this->status) {
            PosBillStatus::Waiting => $this->expires_at->isPast() ? PosBillStatus::Expired : PosBillStatus::Waiting,
            PosBillStatus::Authorized => $this->authorization_expires_at?->isPast() === true ? PosBillStatus::Expired : PosBillStatus::Authorized,
            default => $this->status,
        };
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
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
