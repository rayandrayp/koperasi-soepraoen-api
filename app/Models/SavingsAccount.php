<?php

namespace App\Models;

use App\Enums\SavingKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Rekening simpanan anggota. Kolom saldo hanya cache dari savings_transactions dan hanya diubah SavingsLedger.
 *
 * @property int $id
 * @property int $member_id
 * @property int $balance_pokok
 * @property int $balance_wajib
 * @property int $balance_sukarela
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 */
class SavingsAccount extends Model
{
    protected $guarded = ['id', 'balance_pokok', 'balance_wajib', 'balance_sukarela'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Rekening simpanan tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'balance_pokok' => 'integer',
            'balance_wajib' => 'integer',
            'balance_sukarela' => 'integer',
        ];
    }

    public function balance(SavingKind $kind): int
    {
        return (int) $this->getAttribute($kind->column());
    }

    public function total(): int
    {
        return $this->balance_pokok + $this->balance_wajib + $this->balance_sukarela;
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return HasMany<SavingsTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(SavingsTransaction::class);
    }
}
