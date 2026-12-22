<?php

namespace App\Http\Resources;

use App\Enums\DeductionOutcome;
use App\Models\SavingsLoanPostingCreditInstallment;
use App\Models\SavingsLoanPostingInstallment;
use App\Models\SavingsLoanPostingItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu anggota di daftar potongan beserta hasil rekonsiliasinya.
 *
 * @mixin SavingsLoanPostingItem
 */
class SavingsLoanPostingItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'member' => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
                'work_unit' => $this->member->workUnit->name,
                'status' => $this->member->status,
            ],
            'wajib_amount' => $this->wajib_amount,
            'installment_amount' => $this->installment_amount,
            /** Angsuran kredit belanja periode ini. */
            'credit_amount' => $this->credit_amount,
            'total_amount' => $this->total_amount,
            /** Null sebelum realisasi diunggah; `full`, `partial`, `failed`, `missing`, atau `mismatch`. */
            'status' => $this->status,
            'status_label' => $this->status?->label(),
            /** Nominal terpotong menurut realisasi; null bila anggota tidak ada di berkas. */
            'deducted' => $this->deducted,
            /** Keterangan dari bagian keuangan. */
            'note' => $this->note,
            'wajib_posted' => $this->wajib_posted,
            'installments_posted' => $this->installments_posted,
            'credits_posted' => $this->credits_posted,
            'unallocated' => $this->unallocated,
            'savings_transaction_id' => $this->savings_transaction_id,
            /**
             * Angsuran yang ikut dipotong. `outcome`: `paid`, `failed` (menjadi tunggakan), `skipped` (sudah dibayar dengan
             * cara lain), atau null sebelum rekonsiliasi.
             *
             * @var list<array{loan_id: int, loan_number: string, installment_number: int, period: string, amount: int, outcome: DeductionOutcome|null, failure_reason: string|null, loan_payment_id: int|null}>
             */
            'installments' => $this->installments->map(fn (SavingsLoanPostingInstallment $installment) => [
                'loan_id' => $installment->loan_id,
                'loan_number' => $installment->loan->number,
                'installment_number' => $installment->loanInstallment->number,
                'period' => $installment->loanInstallment->period,
                'amount' => $installment->amount,
                'outcome' => $installment->outcome,
                'failure_reason' => $installment->failure_reason,
                'loan_payment_id' => $installment->loan_payment_id,
            ])->all(),
            /**
             * Angsuran kredit belanja yang ikut dipotong, dialokasikan setelah angsuran pinjaman. `outcome` seperti
             * `installments`; `skipped` juga untuk kredit yang dibatalkan sejak daftar dibuat.
             *
             * @var list<array{store_credit_id: int, credit_number: string, installment_number: int, period: string, amount: int, outcome: DeductionOutcome|null, failure_reason: string|null, store_credit_payment_id: int|null}>
             */
            'credit_installments' => $this->creditInstallments->map(fn (SavingsLoanPostingCreditInstallment $installment) => [
                'store_credit_id' => $installment->store_credit_id,
                'credit_number' => $installment->credit->number,
                'installment_number' => $installment->creditInstallment->number,
                'period' => $installment->creditInstallment->period,
                'amount' => $installment->amount,
                'outcome' => $installment->outcome,
                'failure_reason' => $installment->failure_reason,
                'store_credit_payment_id' => $installment->store_credit_payment_id,
            ])->all(),
        ];
    }
}
