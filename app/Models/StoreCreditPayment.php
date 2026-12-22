<?php

namespace App\Models;

use App\Enums\StoreCreditPaymentType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Baris ledger pembayaran kredit belanja: hanya boleh ditambah.
 *
 * @property int $id
 * @property int $store_credit_id
 * @property StoreCreditPaymentType $type
 * @property int $principal
 * @property int $service
 * @property string $description
 * @property string|null $idempotency_key
 * @property int|null $user_id
 * @property int|null $savings_loan_posting_id
 * @property Carbon $created_at
 * @property-read StoreCredit $credit
 * @property-read User|null $user
 * @property-read Collection<int, StoreCreditInstallment> $installments
 */
class StoreCreditPayment extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Pembayaran kredit belanja tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Pembayaran kredit belanja tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => StoreCreditPaymentType::class,
            'principal' => 'integer',
            'service' => 'integer',
        ];
    }

    public function total(): int
    {
        return $this->principal + $this->service;
    }

    /**
     * @return BelongsTo<StoreCredit, $this>
     */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(StoreCredit::class, 'store_credit_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<StoreCreditInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(StoreCreditInstallment::class)->orderBy('number');
    }
}
