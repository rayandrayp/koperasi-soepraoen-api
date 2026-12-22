<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\ErrorCode;
use App\Enums\SavingsLoanPostingStatus;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\SavingsLoanPosting;
use App\Models\SavingsLoanPostingCreditInstallment;
use App\Models\SavingsLoanPostingInstallment;
use App\Models\SavingsLoanPostingItem;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeductionController extends Controller
{
    /**
     * Daftar potongan gaji per anggota
     *
     * Daftar potongan simpan pinjam satu periode: simpanan wajib, angsuran per pinjaman, dan angsuran kredit belanja
     * per kredit; angkanya sama dengan berkas daftar potongan yang dikirim ke bagian keuangan. `period_status`
     * `closed` = sudah diposting (final), `open` = belum. Realisasi (`realization`, `outcome`) hanya diisi untuk
     * periode `closed`. Periode `open` ditolak `PERIOD_NOT_CLOSED` (409) kecuali `include_open=1`. Urut per baris
     * daftar; ikuti `meta.next_cursor` sampai `meta.has_more` false. Cakupan: `deductions`. Error: `NOT_FOUND` bila
     * periode belum punya daftar potongan.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            /** Periode potong gaji (YYYY-MM). */
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            /** `1` untuk menerima periode yang belum diposting (angka sementara). */
            'include_open' => ['sometimes', 'boolean'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
        ], ['period.regex' => 'Periode harus berformat YYYY-MM.']);
        $serverTime = now()->toIso8601ZuluString();

        /** @var SavingsLoanPosting $posting */
        $posting = SavingsLoanPosting::query()
            ->where('period', $request->string('period')->value())
            ->where('status', '!=', SavingsLoanPostingStatus::Cancelled->value)
            ->latest('id')
            ->firstOrFail();
        $closed = $posting->status === SavingsLoanPostingStatus::Posted;
        if (! $closed && ! $request->boolean('include_open')) {
            throw new BusinessException(ErrorCode::PeriodNotClosed, "Periode {$posting->period} belum diposting; angkanya masih bisa berubah. Kirim include_open=1 untuk tetap mengambilnya.", 409);
        }

        $page = SyncCursor::byId(
            SavingsLoanPostingItem::query()
                ->where('savings_loan_posting_id', $posting->id)
                ->with(['member', 'installments.loan', 'installments.loanInstallment', 'creditInstallments.credit', 'creditInstallments.creditInstallment']),
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return response()->json([
            /** @var list<array{member_id: int, member_number: string, usipa_customer_id: string|null, name: string, wajib_amount: int, installment_amount: int, credit_amount: int, total_amount: int, installments: list<array{loan_number: string, installment_number: int, period: string, amount: int, outcome: string|null, failure_reason: string|null}>, credit_installments: list<array{credit_number: string, installment_number: int, period: string, amount: int, outcome: string|null, failure_reason: string|null}>, realization: array{status: string|null, deducted: int|null, note: string|null, wajib_posted: int, installments_posted: int, credits_posted: int, unallocated: int}|null}> */
            'data' => $page['items']->map(fn (SavingsLoanPostingItem $item) => [
                'member_id' => $item->member->id,
                'member_number' => $item->member->member_number,
                'usipa_customer_id' => $item->member->usipa_customer_id,
                'name' => $item->member->name,
                'wajib_amount' => $item->wajib_amount,
                'installment_amount' => $item->installment_amount,
                'credit_amount' => $item->credit_amount,
                'total_amount' => $item->total_amount,
                'installments' => $item->installments->map(fn (SavingsLoanPostingInstallment $installment) => [
                    'loan_number' => $installment->loan->number,
                    'installment_number' => $installment->loanInstallment->number,
                    'period' => $installment->loanInstallment->period,
                    'amount' => $installment->amount,
                    'outcome' => $closed ? $installment->outcome?->value : null,
                    'failure_reason' => $closed ? $installment->failure_reason : null,
                ])->values()->all(),
                'credit_installments' => $item->creditInstallments->map(fn (SavingsLoanPostingCreditInstallment $installment) => [
                    'credit_number' => $installment->credit->number,
                    'installment_number' => $installment->creditInstallment->number,
                    'period' => $installment->creditInstallment->period,
                    'amount' => $installment->amount,
                    'outcome' => $closed ? $installment->outcome?->value : null,
                    'failure_reason' => $closed ? $installment->failure_reason : null,
                ])->values()->all(),
                'realization' => $closed ? [
                    'status' => $item->status?->value,
                    'deducted' => $item->deducted,
                    'note' => $item->note,
                    'wajib_posted' => $item->wajib_posted,
                    'installments_posted' => $item->installments_posted,
                    'credits_posted' => $item->credits_posted,
                    'unallocated' => $item->unallocated,
                ] : null,
            ])->all(),
            'meta' => [
                'period' => $posting->period,
                /** `closed` (sudah diposting, final) atau `open` (sementara). */
                'period_status' => $closed ? 'closed' : 'open',
                'posted_at' => $posting->posted_at?->toIso8601ZuluString(),
                /** Total seluruh daftar periode ini (bukan hanya halaman ini). */
                'totals' => [
                    'member_count' => $posting->member_count,
                    'installment_count' => $posting->installment_count,
                    'credit_installment_count' => $posting->credit_installment_count,
                    'wajib' => $posting->wajib_total,
                    'installments' => $posting->installment_total,
                    'credits' => $posting->credit_total,
                    'total' => $posting->deductionTotal(),
                ],
                /** Hasil posting; null untuk periode `open`. */
                'realization' => $closed ? [
                    'total' => $posting->realization_total,
                    'wajib' => $posting->posted_wajib,
                    'installments' => $posting->posted_installments,
                    'credits' => $posting->posted_credits,
                    'unallocated' => $posting->unallocated_total,
                    'failed_member_count' => $posting->failed_member_count,
                ] : null,
                /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
                'next_cursor' => $page['next_cursor'],
                'has_more' => $page['has_more'],
                /** Waktu server saat permintaan diterima (ISO 8601 UTC). */
                'server_time' => $serverTime,
            ],
        ]);
    }
}
