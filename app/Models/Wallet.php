<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Dompet anggota. `balance` hanya cache dari wallet_transactions dan hanya diubah WalletLedger.
 *
 * @property int $id
 * @property int $member_id
 * @property int $balance
 * @property string|null $pin_hash
 * @property int $pin_failed_attempts
 * @property Carbon|null $locked_until
 * @property Carbon|null $pin_set_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 */
class Wallet extends Model
{
    protected $guarded = ['id', 'balance'];

    protected $hidden = ['pin_hash'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Dompet tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance' => 'integer',
            'pin_failed_attempts' => 'integer',
            'locked_until' => 'datetime',
            'pin_set_at' => 'datetime',
        ];
    }

    public function isPinLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return HasMany<WalletTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }
}
