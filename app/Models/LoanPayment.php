<?php

namespace App\Models;

use App\Enums\LoanPaymentType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Baris ledger pembayaran pinjaman: hanya boleh ditambah.
 *
 * @property int $id
 * @property int $loan_id
 * @property LoanPaymentType $type
 * @property int $principal
 * @property int $interest
 * @property string|null $description
 * @property string|null $idempotency_key
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property-read Loan $loan
 * @property-read User|null $user
 * @property-read Collection<int, LoanInstallment> $installments
 */
class LoanPayment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Pembayaran pinjaman tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Pembayaran pinjaman tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LoanPaymentType::class,
            'principal' => 'integer',
            'interest' => 'integer',
        ];
    }

    public function total(): int
    {
        return $this->principal + $this->interest;
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<LoanInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('number');
    }
}
