<?php

namespace App\Models;

use App\Enums\DeductionOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Angsuran kredit belanja di daftar potongan seorang anggota.
 *
 * @property int $id
 * @property int $savings_loan_posting_item_id
 * @property int $store_credit_installment_id
 * @property int $store_credit_id
 * @property int $amount
 * @property DeductionOutcome|null $outcome
 * @property string|null $failure_reason
 * @property int|null $store_credit_payment_id
 * @property-read StoreCreditInstallment $creditInstallment
 * @property-read StoreCredit $credit
 */
class SavingsLoanPostingCreditInstallment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'outcome' => DeductionOutcome::class,
        ];
    }

    /**
     * @return BelongsTo<StoreCreditInstallment, $this>
     */
    public function creditInstallment(): BelongsTo
    {
        return $this->belongsTo(StoreCreditInstallment::class, 'store_credit_installment_id');
    }

    /**
     * @return BelongsTo<StoreCredit, $this>
     */
    public function credit(): BelongsTo
    {
        return $this->belongsTo(StoreCredit::class, 'store_credit_id');
    }
}
