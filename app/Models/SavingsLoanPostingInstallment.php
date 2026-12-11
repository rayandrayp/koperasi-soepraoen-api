<?php

namespace App\Models;

use App\Enums\DeductionOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Angsuran di daftar potongan seorang anggota.
 *
 * @property int $id
 * @property int $savings_loan_posting_item_id
 * @property int $loan_installment_id
 * @property int $loan_id
 * @property int $amount
 * @property DeductionOutcome|null $outcome
 * @property string|null $failure_reason
 * @property int|null $loan_payment_id
 * @property-read LoanInstallment $loanInstallment
 * @property-read Loan $loan
 */
class SavingsLoanPostingInstallment extends Model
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
     * @return BelongsTo<LoanInstallment, $this>
     */
    public function loanInstallment(): BelongsTo
    {
        return $this->belongsTo(LoanInstallment::class);
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }
}
