<?php

namespace App\Models;

use App\Enums\PayTokenStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kode bayar 12 digit yang ditunjukkan anggota dan dipindai kasir.
 *
 * @property int $id
 * @property string $code
 * @property int $member_id
 * @property PayTokenStatus $status
 * @property Carbon $expires_at
 * @property int|null $claimed_by
 * @property int|null $cash_shift_id
 * @property Carbon|null $claimed_at
 * @property Carbon|null $claim_expires_at
 * @property int|null $claimed_amount
 * @property int|null $sale_id
 * @property Carbon|null $used_at
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 * @property-read User|null $claimer
 * @property-read Sale|null $sale
 */
class WalletPayToken extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PayTokenStatus::class,
            'expires_at' => 'datetime',
            'claimed_at' => 'datetime',
            'claim_expires_at' => 'datetime',
            'claimed_amount' => 'integer',
            'used_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * Status yang berlaku sekarang: kode aktif yang lewat waktu, atau tebusan yang tidak
     * difinalisasi tepat waktu, dianggap `expired`.
     */
    public function effectiveStatus(): PayTokenStatus
    {
        return match ($this->status) {
            PayTokenStatus::Active => $this->expires_at->isPast() ? PayTokenStatus::Expired : PayTokenStatus::Active,
            PayTokenStatus::Claimed => $this->claim_expires_at?->isPast() === true ? PayTokenStatus::Expired : PayTokenStatus::Claimed,
            default => $this->status,
        };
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
    public function claimer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'claimed_by');
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
