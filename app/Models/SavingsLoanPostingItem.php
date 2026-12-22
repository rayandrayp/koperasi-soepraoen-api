<?php

namespace App\Models;

use App\Enums\DeductionResult;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu anggota di daftar potongan: tagihan (snapshot) dan hasil rekonsiliasinya.
 *
 * @property int $id
 * @property int $savings_loan_posting_id
 * @property int $member_id
 * @property int $wajib_amount
 * @property int $installment_amount
 * @property int $credit_amount
 * @property int $total_amount
 * @property DeductionResult|null $status
 * @property int|null $deducted
 * @property string|null $note
 * @property int $wajib_posted
 * @property int $installments_posted
 * @property int $credits_posted
 * @property int $unallocated
 * @property int|null $savings_transaction_id
 * @property-read SavingsLoanPosting $posting
 * @property-read Member $member
 * @property-read Collection<int, SavingsLoanPostingInstallment> $installments
 * @property-read Collection<int, SavingsLoanPostingCreditInstallment> $creditInstallments
 */
class SavingsLoanPostingItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'wajib_amount' => 'integer',
            'installment_amount' => 'integer',
            'credit_amount' => 'integer',
            'total_amount' => 'integer',
            'status' => DeductionResult::class,
            'deducted' => 'integer',
            'wajib_posted' => 'integer',
            'installments_posted' => 'integer',
            'credits_posted' => 'integer',
            'unallocated' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<SavingsLoanPosting, $this>
     */
    public function posting(): BelongsTo
    {
        return $this->belongsTo(SavingsLoanPosting::class, 'savings_loan_posting_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return HasMany<SavingsLoanPostingInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(SavingsLoanPostingInstallment::class)->orderBy('loan_id')->orderBy('loan_installment_id');
    }

    /**
     * @return HasMany<SavingsLoanPostingCreditInstallment, $this>
     */
    public function creditInstallments(): HasMany
    {
        return $this->hasMany(SavingsLoanPostingCreditInstallment::class)->orderBy('store_credit_id')->orderBy('store_credit_installment_id');
    }
}
