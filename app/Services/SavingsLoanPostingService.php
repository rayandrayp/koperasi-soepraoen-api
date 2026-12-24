<?php

namespace App\Services;

use App\Enums\DeductionIssue;
use App\Enums\DeductionOutcome;
use App\Enums\DeductionResult;
use App\Enums\ErrorCode;
use App\Enums\LoanPaymentType;
use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Enums\SavingKind;
use App\Enums\SavingsLoanPostingStatus;
use App\Enums\SavingsTransactionType;
use App\Enums\StoreCreditPaymentType;
use App\Enums\StoreCreditStatus;
use App\Exceptions\BusinessException;
use App\Imports\CsvReader;
use App\Imports\CsvValue;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsLoanPosting;
use App\Models\SavingsLoanPostingCreditInstallment;
use App\Models\SavingsLoanPostingInstallment;
use App\Models\SavingsLoanPostingIssue;
use App\Models\SavingsLoanPostingItem;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Potong gaji simpan pinjam, dua arah dengan bagian keuangan:
 * 1. daftar potongan (simpanan wajib + angsuran pinjaman + angsuran kredit belanja periode itu) disimpan sebagai
 *    snapshot dan diunduh;
 * 2. realisasi (nominal yang benar-benar terpotong per anggota) diunggah dan dicocokkan;
 * 3. posting sekali per periode: simpanan wajib dan angsuran terpotong dicatat, angsuran gagal potong menjadi tunggakan.
 * Sistem tidak mengakses data gaji dan tidak menyentuh saldo belanja.
 */
class SavingsLoanPostingService
{
    public const REALIZATION_COLUMNS = ['periode', 'no_anggota', 'terpotong'];

    public function __construct(
        private readonly CsvReader $csv,
        private readonly SavingsLedger $savings,
        private readonly LoanService $loans,
        private readonly AuditLogger $audit,
        private readonly StoreCreditService $credits,
    ) {}

    /**
     * Membuat daftar potongan periode berikutnya. Membuat ulang membatalkan daftar lama yang belum diposting.
     */
    public function create(string $period, User $user): SavingsLoanPosting
    {
        $this->assertPostable($period);

        try {
            return DB::transaction(function () use ($period, $user) {
                SavingsLoanPosting::query()
                    ->where('period', $period)
                    ->whereIn('status', [SavingsLoanPostingStatus::Draft->value, SavingsLoanPostingStatus::Reconciled->value])
                    ->update(['status' => SavingsLoanPostingStatus::Cancelled->value, 'cancelled_at' => now()]);

                return $this->snapshot($period, $user);
            });
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'open_period')) {
                throw new BusinessException(ErrorCode::ImportStale, 'Daftar potongan periode ini baru saja dibuat oleh admin lain. Muat ulang halaman.', 409);
            }

            throw $e;
        }
    }

    /**
     * Mencocokkan realisasi dari bagian keuangan dengan daftar potongan. Unggah ulang menggantikan hasil sebelumnya.
     */
    public function reconcile(SavingsLoanPosting $posting, UploadedFile $file, User $user): SavingsLoanPosting
    {
        $parsed = $this->csv->read((string) $file->getRealPath());

        $missing = array_diff(self::REALIZATION_COLUMNS, $parsed['headers']);
        if ($missing !== []) {
            throw ValidationException::withMessages(['file' => ['Kolom wajib tidak ada: '.implode(', ', $missing).'.']]);
        }

        return DB::transaction(function () use ($posting, $file, $user, $parsed) {
            $locked = $this->lockOpen($posting);

            /** @var Collection<int, SavingsLoanPostingItem> $items */
            $items = $locked->items()->with(['member', 'installments.loanInstallment', 'creditInstallments.creditInstallment', 'creditInstallments.credit'])->get();
            $byNumber = $items->keyBy(fn (SavingsLoanPostingItem $item) => $item->member->member_number);

            /** @var array<string, array{deducted: int, note: string|null}> $matched */
            $matched = [];
            $issues = [];
            $realizationTotal = 0;

            foreach ($parsed['rows'] as $row) {
                $values = $row['values'];
                $number = CsvValue::memberNumber($values['no_anggota'] ?? '');
                $raw = trim($values['terpotong'] ?? '');
                $amount = CsvValue::rupiah($raw);
                $amount = is_int($amount) ? $amount : null;
                $note = trim($values['keterangan'] ?? '');
                $realizationTotal += $amount ?? 0;

                $issue = match (true) {
                    CsvValue::period($values['periode'] ?? '') !== $locked->period => DeductionIssue::PeriodMismatch,
                    $amount === null => DeductionIssue::InvalidAmount,
                    ! $byNumber->has($number) => DeductionIssue::UnknownMember,
                    isset($matched[$number]) => DeductionIssue::Duplicate,
                    default => null,
                };

                if ($issue === null) {
                    $matched[$number] = ['deducted' => (int) $amount, 'note' => $note === '' ? null : mb_substr($note, 0, 255)];

                    continue;
                }

                $issues[] = [
                    'savings_loan_posting_id' => $locked->id,
                    'row_number' => $row['line'],
                    'member_number' => mb_substr($number, 0, 30),
                    'name' => mb_substr(trim($values['nama'] ?? ''), 0, 255) ?: null,
                    'raw_amount' => mb_substr($raw, 0, 50),
                    'amount' => $amount,
                    'issue' => $issue->value,
                    'note' => $note === '' ? null : mb_substr($note, 0, 255),
                ];
            }

            $totals = ['wajib' => 0, 'installments' => 0, 'credits' => 0, 'unallocated' => 0, 'failed' => 0];
            foreach ($items as $item) {
                $this->allocate($item, $matched[$item->member->member_number] ?? null);

                $totals['wajib'] += $item->wajib_posted;
                $totals['installments'] += $item->installments_posted;
                $totals['credits'] += $item->credits_posted;
                $totals['unallocated'] += $item->unallocated;
                $totals['failed'] += $item->status === DeductionResult::Full ? 0 : 1;
            }

            $locked->issues()->delete();
            foreach (array_chunk($issues, 500) as $chunk) {
                SavingsLoanPostingIssue::query()->insert($chunk);
            }

            $locked->update([
                'status' => SavingsLoanPostingStatus::Reconciled,
                'original_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                'file_hash' => hash_file('sha256', (string) $file->getRealPath()),
                'realization_total' => $realizationTotal,
                'posted_wajib' => $totals['wajib'],
                'posted_installments' => $totals['installments'],
                'posted_credits' => $totals['credits'],
                'unallocated_total' => $totals['unallocated'] + array_sum(array_map(fn (array $issue) => $issue['amount'] ?? 0, $issues)),
                'failed_member_count' => $totals['failed'],
                'issue_count' => count($issues),
                'reconciled_by' => $user->id,
                'reconciled_at' => now(),
            ]);

            return $locked;
        });
    }

    /**
     * Posting hasil rekonsiliasi. `control_total` harus sama dengan total terpotong di berkas realisasi.
     * Pengulangan dengan Idempotency-Key dan total yang sama mengembalikan posting yang sama.
     *
     * @return array{0: SavingsLoanPosting, 1: bool} posting dan apakah ini hasil pengulangan
     */
    public function post(SavingsLoanPosting $posting, int $controlTotal, User $user, string $idempotencyKey): array
    {
        try {
            return DB::transaction(function () use ($posting, $controlTotal, $user, $idempotencyKey) {
                /** @var SavingsLoanPosting $locked */
                $locked = SavingsLoanPosting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === SavingsLoanPostingStatus::Posted && $locked->idempotency_key === $idempotencyKey) {
                    if ($locked->control_total !== $controlTotal) {
                        throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai dengan total kontrol yang berbeda.', 422);
                    }

                    return [$locked, true];
                }

                match ($locked->status) {
                    SavingsLoanPostingStatus::Posted => throw new BusinessException(ErrorCode::ImportAlreadyCommitted, 'Potongan periode ini sudah diposting.', 409),
                    SavingsLoanPostingStatus::Cancelled => throw new BusinessException(ErrorCode::ImportCancelled, 'Daftar potongan ini sudah dibatalkan.', 409),
                    SavingsLoanPostingStatus::Draft => throw new BusinessException(ErrorCode::ValidationFailed, 'Unggah realisasi dari bagian keuangan sebelum posting.', 422, [
                        'file' => ['Realisasi potong gaji belum diunggah.'],
                    ]),
                    SavingsLoanPostingStatus::Reconciled => null,
                };

                $this->assertPostable($locked->period);

                if ($controlTotal !== $locked->realization_total) {
                    throw new BusinessException(ErrorCode::ReconciliationMismatch, sprintf(
                        'Total kontrol (Rp %s) tidak sama dengan total terpotong di berkas realisasi (Rp %s).',
                        self::rupiah($controlTotal),
                        self::rupiah((int) $locked->realization_total),
                    ), 422);
                }

                // Status diubah lebih dulu: indeks unik periode menyerialkan posting yang bersamaan.
                $locked->update([
                    'status' => SavingsLoanPostingStatus::Posted,
                    'control_total' => $controlTotal,
                    'posted_by' => $user->id,
                    'posted_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                ]);

                /** @var Collection<int, SavingsLoanPostingItem> $items */
                $items = $locked->items()->with(['installments', 'creditInstallments'])->orderBy('member_id')->get();
                $this->apply($locked, $items, $user);

                $this->audit->record('savings_loan_posting.posted', $locked, null, [
                    'period' => $locked->period,
                    'members' => $items->count(),
                    'wajib' => $locked->posted_wajib,
                    'installments' => $locked->posted_installments,
                    'credits' => $locked->posted_credits,
                    'unallocated' => $locked->unallocated_total,
                    'failed_members' => $locked->failed_member_count,
                    'control_total' => $controlTotal,
                ]);

                return [$locked, false];
            });
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'posted_period')) {
                throw new BusinessException(ErrorCode::PeriodAlreadyPosted, 'Potongan periode '.SalaryTopupService::periodName($posting->period).' sudah diposting.', 409);
            }

            throw $e;
        }
    }

    public function cancel(SavingsLoanPosting $posting): SavingsLoanPosting
    {
        return DB::transaction(function () use ($posting) {
            $locked = $this->lockOpen($posting);
            $locked->update(['status' => SavingsLoanPostingStatus::Cancelled, 'cancelled_at' => now()]);

            return $locked;
        });
    }

    /**
     * Daftar potongan untuk bagian keuangan.
     */
    public function deductionListCsv(SavingsLoanPosting $posting): string
    {
        $rows = [['periode', 'no_anggota', 'nama', 'unit_kerja', 'simpanan_wajib', 'angsuran', 'kredit_belanja', 'total_potong']];

        foreach ($this->itemsForExport($posting) as $item) {
            $rows[] = [
                $posting->period,
                $item->member->member_number,
                $item->member->name,
                $item->member->workUnit->name,
                $item->wajib_amount,
                $item->installment_amount,
                $item->credit_amount,
                $item->total_amount,
            ];
        }

        return self::toCsv($rows);
    }

    /**
     * Anggota yang tidak terpotong penuh, dana yang belum teralokasi, dan baris berkas yang tidak cocok.
     */
    public function followUpCsv(SavingsLoanPosting $posting): string
    {
        $rows = [['periode', 'baris', 'no_anggota', 'nama', 'total_potong', 'terpotong', 'belum_teralokasi', 'status', 'keterangan']];

        foreach ($this->itemsForExport($posting) as $item) {
            if ($item->status === null || ($item->status === DeductionResult::Full && $item->unallocated === 0)) {
                continue;
            }

            $rows[] = [
                $posting->period,
                '',
                $item->member->member_number,
                $item->member->name,
                $item->total_amount,
                $item->deducted ?? 0,
                $item->unallocated,
                $item->status->label(),
                $item->note ?? '',
            ];
        }

        foreach ($posting->issues as $issue) {
            $rows[] = [
                $posting->period,
                $issue->row_number,
                $issue->member_number,
                $issue->name ?? '',
                '',
                $issue->raw_amount,
                $issue->amount ?? 0,
                $issue->issue->label(),
                $issue->note ?? '',
            ];
        }

        return self::toCsv($rows);
    }

    /**
     * Periode yang diminta harus periode berikutnya (berurutan) dan bulannya sudah tiba.
     */
    private function assertPostable(string $period): void
    {
        if (SavingsLoanPosting::query()->where('posted_period', $period)->exists()) {
            throw new BusinessException(ErrorCode::PeriodAlreadyPosted, 'Potongan periode '.SalaryTopupService::periodName($period).' sudah diposting.', 409);
        }

        $next = SavingsLoanPeriods::next();
        if ($period !== $next) {
            throw new BusinessException(ErrorCode::PeriodNotOpen, 'Posting harus berurutan; periode berikutnya adalah '.SalaryTopupService::periodName($next).'.', 422);
        }

        if ($period > LoanCalculator::currentPeriod()) {
            throw new BusinessException(ErrorCode::PeriodNotOpen, 'Periode '.SalaryTopupService::periodName($period).' baru dapat diproses mulai bulan itu.', 422);
        }
    }

    private function snapshot(string $period, User $user): SavingsLoanPosting
    {
        $wajib = max(0, (int) config('koperasi.savings_loan.mandatory_monthly'));

        /** @var \Illuminate\Support\Collection<int, Collection<int, LoanInstallment>> $installments */
        $installments = LoanInstallment::query()
            ->select('loan_installments.*', 'loans.member_id')
            ->join('loans', 'loans.id', '=', 'loan_installments.loan_id')
            ->where('loans.status', LoanStatus::Active->value)
            ->where('loan_installments.period', $period)
            ->whereNull('loan_installments.paid_at')
            ->orderBy('loan_installments.loan_id')
            ->orderBy('loan_installments.number')
            ->get()
            ->groupBy(fn (LoanInstallment $installment) => (int) $installment->getAttribute('member_id'));

        /** @var \Illuminate\Support\Collection<int, Collection<int, StoreCreditInstallment>> $creditInstallments */
        $creditInstallments = StoreCreditInstallment::query()
            ->select('store_credit_installments.*', 'store_credits.member_id')
            ->join('store_credits', 'store_credits.id', '=', 'store_credit_installments.store_credit_id')
            ->where('store_credits.status', StoreCreditStatus::Active->value)
            ->where('store_credit_installments.period', $period)
            ->whereNull('store_credit_installments.paid_at')
            ->orderBy('store_credit_installments.store_credit_id')
            ->orderBy('store_credit_installments.number')
            ->get()
            ->groupBy(fn (StoreCreditInstallment $installment) => (int) $installment->getAttribute('member_id'));

        // Simpanan wajib untuk anggota aktif; anggota nonaktif hanya bila masih punya angsuran.
        $activeIds = $wajib > 0 ? Member::query()->where('status', MemberStatus::Active->value)->pluck('id')->map(fn (mixed $id) => (int) $id)->all() : [];
        $memberIds = array_values(array_unique([...$activeIds, ...$installments->keys()->all(), ...$creditInstallments->keys()->all()]));
        sort($memberIds);
        $active = array_fill_keys($activeIds, true);

        $rows = [];
        foreach ($memberIds as $memberId) {
            $memberWajib = isset($active[$memberId]) ? $wajib : 0;
            $installmentAmount = (int) ($installments->get($memberId)?->sum(fn (LoanInstallment $installment) => $installment->total()) ?? 0);
            $creditAmount = (int) ($creditInstallments->get($memberId)?->sum(fn (StoreCreditInstallment $installment) => $installment->total()) ?? 0);
            $rows[$memberId] = ['wajib' => $memberWajib, 'installments' => $installmentAmount, 'credits' => $creditAmount];
        }

        $posting = SavingsLoanPosting::create([
            'period' => $period,
            'status' => SavingsLoanPostingStatus::Draft,
            'member_count' => count($rows),
            'installment_count' => $installments->sum(fn (Collection $group) => $group->count()),
            'wajib_total' => array_sum(array_column($rows, 'wajib')),
            'installment_total' => array_sum(array_column($rows, 'installments')),
            'credit_installment_count' => $creditInstallments->sum(fn (Collection $group) => $group->count()),
            'credit_total' => array_sum(array_column($rows, 'credits')),
            'created_by' => $user->id,
        ]);

        $records = [];
        foreach ($rows as $memberId => $row) {
            $records[] = [
                'savings_loan_posting_id' => $posting->id,
                'member_id' => $memberId,
                'wajib_amount' => $row['wajib'],
                'installment_amount' => $row['installments'],
                'credit_amount' => $row['credits'],
                'total_amount' => $row['wajib'] + $row['installments'] + $row['credits'],
            ];
        }
        foreach (array_chunk($records, 500) as $chunk) {
            SavingsLoanPostingItem::query()->insert($chunk);
        }

        $itemIds = SavingsLoanPostingItem::query()->where('savings_loan_posting_id', $posting->id)->pluck('id', 'member_id');
        $records = [];
        foreach ($installments as $memberId => $group) {
            foreach ($group as $installment) {
                $records[] = [
                    'savings_loan_posting_item_id' => $itemIds[$memberId],
                    'loan_installment_id' => $installment->id,
                    'loan_id' => $installment->loan_id,
                    'amount' => $installment->total(),
                ];
            }
        }
        foreach (array_chunk($records, 500) as $chunk) {
            SavingsLoanPostingInstallment::query()->insert($chunk);
        }

        $records = [];
        foreach ($creditInstallments as $memberId => $group) {
            foreach ($group as $installment) {
                $records[] = [
                    'savings_loan_posting_item_id' => $itemIds[$memberId],
                    'store_credit_installment_id' => $installment->id,
                    'store_credit_id' => $installment->store_credit_id,
                    'amount' => $installment->total(),
                ];
            }
        }
        foreach (array_chunk($records, 500) as $chunk) {
            SavingsLoanPostingCreditInstallment::query()->insert($chunk);
        }

        return $posting;
    }

    /**
     * Alokasi nominal terpotong: simpanan wajib dulu, lalu angsuran pinjaman utuh satu per satu, lalu angsuran kredit
     * belanja utuh satu per satu. Nominal di bawah simpanan wajib atau di atas tagihan tidak dicatat sampai
     * diklarifikasi. Angsuran yang sudah dibayar dengan cara lain, atau kreditnya dibatalkan, sejak daftar dibuat
     * dilewati; nominalnya menjadi dana belum teralokasi.
     *
     * @param  array{deducted: int, note: string|null}|null  $match
     */
    private function allocate(SavingsLoanPostingItem $item, ?array $match): void
    {
        $open = $item->installments->filter(fn (SavingsLoanPostingInstallment $installment) => $installment->loanInstallment->paid_at === null);
        $outcomes = [];
        foreach ($item->installments as $installment) {
            $outcomes[$installment->id] = $installment->loanInstallment->paid_at === null ? null : [DeductionOutcome::Skipped, null];
        }
        $openCredits = $item->creditInstallments->filter(fn (SavingsLoanPostingCreditInstallment $installment) => self::creditOpen($installment));
        $creditOutcomes = [];
        foreach ($item->creditInstallments as $installment) {
            $creditOutcomes[$installment->id] = self::creditOpen($installment) ? null : [DeductionOutcome::Skipped, null];
        }
        $failOpen = function (string $reason) use ($open, $openCredits, &$outcomes, &$creditOutcomes) {
            foreach ($open as $installment) {
                $outcomes[$installment->id] = [DeductionOutcome::Failed, $reason];
            }
            foreach ($openCredits as $installment) {
                $creditOutcomes[$installment->id] = [DeductionOutcome::Failed, $reason];
            }
        };

        $deducted = $match['deducted'] ?? null;
        $note = $match['note'] ?? null;
        $wajib = 0;
        $paid = 0;
        $creditsPaid = 0;
        $unallocated = 0;

        if ($match === null) {
            $status = DeductionResult::Missing;
            $failOpen('Tidak tercantum di realisasi potong gaji');
        } elseif ($deducted === 0) {
            $status = DeductionResult::Failed;
            $failOpen('Tidak terpotong'.($note === null ? '' : ': '.mb_strtolower($note)));
        } elseif ($deducted < $item->wajib_amount || $deducted > $item->total_amount) {
            $status = DeductionResult::Mismatch;
            $unallocated = (int) $deducted;
            $failOpen('Nominal realisasi tidak sesuai, menunggu klarifikasi keuangan');
        } else {
            $wajib = $item->wajib_amount;
            $rest = (int) $deducted - $wajib;
            $status = DeductionResult::Full;
            foreach ($open as $installment) {
                if ($rest >= $installment->amount) {
                    $outcomes[$installment->id] = [DeductionOutcome::Paid, null];
                    $rest -= $installment->amount;
                    $paid += $installment->amount;
                } else {
                    $outcomes[$installment->id] = [DeductionOutcome::Failed, $note ?? 'Gaji tidak mencukupi untuk angsuran'];
                    $status = DeductionResult::Partial;
                }
            }
            foreach ($openCredits as $installment) {
                if ($rest >= $installment->amount) {
                    $creditOutcomes[$installment->id] = [DeductionOutcome::Paid, null];
                    $rest -= $installment->amount;
                    $creditsPaid += $installment->amount;
                } else {
                    $creditOutcomes[$installment->id] = [DeductionOutcome::Failed, $note ?? 'Gaji tidak mencukupi untuk angsuran kredit belanja'];
                    $status = DeductionResult::Partial;
                }
            }
            $unallocated = $rest;
        }

        $item->update([
            'status' => $status,
            'deducted' => $deducted,
            'note' => $note,
            'wajib_posted' => $wajib,
            'installments_posted' => $paid,
            'credits_posted' => $creditsPaid,
            'unallocated' => $unallocated,
        ]);

        foreach ($item->installments as $installment) {
            [$outcome, $reason] = $outcomes[$installment->id] ?? [null, null];
            $installment->update(['outcome' => $outcome, 'failure_reason' => $reason === null ? null : mb_substr($reason, 0, 255)]);
        }

        foreach ($item->creditInstallments as $installment) {
            [$outcome, $reason] = $creditOutcomes[$installment->id] ?? [null, null];
            $installment->update(['outcome' => $outcome, 'failure_reason' => $reason === null ? null : mb_substr($reason, 0, 255)]);
        }
    }

    private static function creditOpen(SavingsLoanPostingCreditInstallment $installment): bool
    {
        return $installment->creditInstallment->paid_at === null && $installment->credit->status === StoreCreditStatus::Active;
    }

    /**
     * Mencatat simpanan wajib dan pembayaran angsuran, serta menandai angsuran gagal potong.
     *
     * @param  Collection<int, SavingsLoanPostingItem>  $items  berurutan member_id
     */
    private function apply(SavingsLoanPosting $posting, Collection $items, User $user): void
    {
        $periodName = SalaryTopupService::periodName($posting->period);
        $postingInstallments = $items->flatMap(fn (SavingsLoanPostingItem $item) => $item->installments);
        $paid = $postingInstallments->filter(fn (SavingsLoanPostingInstallment $installment) => $installment->outcome === DeductionOutcome::Paid);

        // Kunci pinjaman berurutan id: pembayaran tunai atau pelunasan yang bersamaan menunggu posting selesai.
        // Jadwal dibaca dengan kunci juga: bacaan biasa memakai snapshot transaksi yang bisa
        // mendahului pembayaran yang baru saja selesai.
        $loanIds = $paid->pluck('loan_id')->unique()->all();
        /** @var Collection<int, Loan> $loans */
        $loans = Loan::query()->whereIn('id', $loanIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $schedules = LoanInstallment::query()->whereIn('loan_id', $loanIds)->orderBy('loan_id')->orderBy('number')->lockForUpdate()->get()->groupBy('loan_id');
        foreach ($loans as $loan) {
            $loan->setRelation('installments', $schedules->get($loan->id) ?? new Collection);
        }

        foreach ($paid as $installment) {
            $loan = $loans->get($installment->loan_id);
            $scheduled = $loan?->installments->firstWhere('id', $installment->loan_installment_id);

            if ($loan === null || $loan->status !== LoanStatus::Active || $scheduled === null || $scheduled->paid_at !== null) {
                throw new BusinessException(ErrorCode::ImportStale, 'Ada angsuran yang sudah dibayar dengan cara lain sejak realisasi diunggah. Unggah ulang berkas realisasi.', 409);
            }
        }

        $accounts = SavingsAccount::query()
            ->whereIn('member_id', $items->filter(fn (SavingsLoanPostingItem $item) => $item->wajib_posted > 0)->pluck('member_id')->all())
            ->get()
            ->keyBy('member_id');

        foreach ($items as $item) {
            if ($item->wajib_posted > 0) {
                /** @var SavingsAccount $account */
                $account = $accounts->get($item->member_id);
                $transaction = $this->savings->record($account, SavingKind::Wajib, SavingsTransactionType::Deposit, $item->wajib_posted, $posting, "Simpanan wajib {$periodName} (potong gaji)");
                $item->update(['savings_transaction_id' => $transaction->id]);
            }
        }

        foreach ($paid->groupBy('loan_id') as $loanId => $group) {
            /** @var Loan $loan */
            $loan = $loans->get($loanId);
            $ids = $group->pluck('loan_installment_id')->all();
            /** @var list<LoanInstallment> $scheduled */
            $scheduled = array_values($loan->installments->whereIn('id', $ids)->all());
            $numbers = implode(', ', array_map(fn (LoanInstallment $installment) => $installment->number, $scheduled));

            $payment = $this->loans->recordPayment(
                $loan,
                LoanPaymentType::PayrollDeduction,
                $scheduled,
                array_sum(array_map(fn (LoanInstallment $installment) => $installment->principal, $scheduled)),
                array_sum(array_map(fn (LoanInstallment $installment) => $installment->interest, $scheduled)),
                "Potong gaji {$periodName} (angsuran ke-{$numbers})",
                null,
                $user,
            );

            SavingsLoanPostingInstallment::query()->whereKey($group->pluck('id')->all())->update(['loan_payment_id' => $payment->id]);
        }

        foreach ($postingInstallments as $installment) {
            if ($installment->outcome === DeductionOutcome::Failed) {
                LoanInstallment::query()->whereKey($installment->loan_installment_id)->whereNull('paid_at')
                    ->update(['deduction_failure' => $installment->failure_reason]);
            }
        }

        $this->applyCredits($posting, $items, $user, $periodName);
    }

    /**
     * Mencatat pembayaran angsuran kredit belanja yang terpotong dan menandai angsuran kredit yang gagal potong.
     *
     * @param  Collection<int, SavingsLoanPostingItem>  $items
     */
    private function applyCredits(SavingsLoanPosting $posting, Collection $items, User $user, string $periodName): void
    {
        $postingInstallments = $items->flatMap(fn (SavingsLoanPostingItem $item) => $item->creditInstallments);
        $paid = $postingInstallments->filter(fn (SavingsLoanPostingCreditInstallment $installment) => $installment->outcome === DeductionOutcome::Paid);

        // Kunci kredit berurutan id; void/retur dan bayar tunai yang bersamaan menunggu posting selesai.
        $creditIds = $paid->pluck('store_credit_id')->unique()->all();
        /** @var Collection<int, StoreCredit> $credits */
        $credits = StoreCredit::query()->whereIn('id', $creditIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $schedules = StoreCreditInstallment::query()->whereIn('store_credit_id', $creditIds)->orderBy('store_credit_id')->orderBy('number')->lockForUpdate()->get()->groupBy('store_credit_id');
        foreach ($credits as $credit) {
            $credit->setRelation('installments', $schedules->get($credit->id) ?? new Collection);
        }

        foreach ($paid as $installment) {
            $credit = $credits->get($installment->store_credit_id);
            $scheduled = $credit?->installments->firstWhere('id', $installment->store_credit_installment_id);

            if ($credit === null || $credit->status !== StoreCreditStatus::Active || $scheduled === null || $scheduled->paid_at !== null) {
                throw new BusinessException(ErrorCode::ImportStale, 'Ada angsuran kredit belanja yang sudah dibayar atau dibatalkan sejak realisasi diunggah. Unggah ulang berkas realisasi.', 409);
            }
        }

        foreach ($paid->groupBy('store_credit_id') as $creditId => $group) {
            /** @var StoreCredit $credit */
            $credit = $credits->get($creditId);
            /** @var list<StoreCreditInstallment> $scheduled */
            $scheduled = array_values($credit->installments->whereIn('id', $group->pluck('store_credit_installment_id')->all())->all());
            $numbers = implode(', ', array_map(fn (StoreCreditInstallment $installment) => $installment->number, $scheduled));

            $payment = $this->credits->recordPayment($credit, StoreCreditPaymentType::PayrollDeduction, $scheduled, "Potong gaji {$periodName} (angsuran ke-{$numbers})", $user, null, $posting);

            SavingsLoanPostingCreditInstallment::query()->whereKey($group->pluck('id')->all())->update(['store_credit_payment_id' => $payment->id]);
        }

        foreach ($postingInstallments as $installment) {
            if ($installment->outcome === DeductionOutcome::Failed) {
                StoreCreditInstallment::query()->whereKey($installment->store_credit_installment_id)->whereNull('paid_at')
                    ->update(['deduction_failure' => $installment->failure_reason]);
            }
        }
    }

    private function lockOpen(SavingsLoanPosting $posting): SavingsLoanPosting
    {
        /** @var SavingsLoanPosting $locked */
        $locked = SavingsLoanPosting::query()->whereKey($posting->id)->lockForUpdate()->firstOrFail();

        match ($locked->status) {
            SavingsLoanPostingStatus::Posted => throw new BusinessException(ErrorCode::ImportAlreadyCommitted, 'Potongan periode ini sudah diposting.', 409),
            SavingsLoanPostingStatus::Cancelled => throw new BusinessException(ErrorCode::ImportCancelled, 'Daftar potongan ini sudah dibatalkan.', 409),
            default => null,
        };

        return $locked;
    }

    /**
     * @return Collection<int, SavingsLoanPostingItem>
     */
    public function itemsForExport(SavingsLoanPosting $posting): Collection
    {
        return $posting->items()->with('member.workUnit')
            ->join('members', 'members.id', '=', 'savings_loan_posting_items.member_id')
            ->orderBy('members.member_number')
            ->select('savings_loan_posting_items.*')
            ->get();
    }

    /**
     * @param  list<list<string|int>>  $rows
     */
    private static function toCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private static function rupiah(int $amount): string
    {
        return number_format($amount, 0, ',', '.');
    }
}
