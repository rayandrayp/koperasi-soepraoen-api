<?php

namespace App\Models;

use App\Enums\CashShiftStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Shift kasir. Tidak dapat diubah setelah ditutup.
 *
 * @property int $id
 * @property int $user_id
 * @property CashShiftStatus $status
 * @property Carbon $opened_at
 * @property int $opening_cash
 * @property Carbon|null $closed_at
 * @property int|null $closed_by
 * @property int|null $expected_cash
 * @property int|null $counted_cash
 * @property int|null $cash_difference
 * @property string|null $closing_note
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read User|null $closer
 * @property-read Collection<int, Sale> $sales
 */
class CashShift extends Model
{
    protected $guarded = ['id', 'open_user_id'];

    protected static function booted(): void
    {
        static::updating(function (CashShift $shift) {
            if ($shift->getOriginal('status') === CashShiftStatus::Closed) {
                throw new LogicException('Shift yang sudah ditutup tidak boleh diubah.');
            }
        });
        static::deleting(fn () => throw new LogicException('Shift tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CashShiftStatus::class,
            'opened_at' => 'datetime',
            'opening_cash' => 'integer',
            'closed_at' => 'datetime',
            'expected_cash' => 'integer',
            'counted_cash' => 'integer',
            'cash_difference' => 'integer',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === CashShiftStatus::Open;
    }

    /**
     * @param  Builder<CashShift>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', CashShiftStatus::Open->value);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * @return HasMany<Sale, $this>
     */
    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }
}
