<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jadwal angsuran kredit belanja: pokok + jasa per periode potong gaji.
 *
 * @property int $id
 * @property int $store_credit_id
 * @property int $number
 * @property string $period
 * @property int $principal
 * @property int $service
 * @property Carbon|null $paid_at
 * @property int|null $store_credit_payment_id
 * @property string|null $deduction_failure
 * @property-read StoreCredit $credit
 * @property-read StoreCreditPayment|null $payment
 */
class StoreCreditInstallment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'principal' => 'integer',
            'service' => 'integer',
            'paid_at' => 'datetime',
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
     * @return BelongsTo<StoreCreditPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(StoreCreditPayment::class, 'store_credit_payment_id');
    }
}
