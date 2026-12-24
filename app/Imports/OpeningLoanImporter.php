<?php

namespace App\Imports;

use App\Enums\LoanPaymentType;
use App\Enums\LoanStatus;
use App\Http\Support\LocalDate;
use App\Models\ImportBatch;
use App\Models\Loan;
use App\Models\LoanInstallment;
use App\Models\Member;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use Illuminate\Support\Facades\Validator;

/**
 * Impor pinjaman berjalan dari sistem lama.
 * Kolom wajib: no_anggota, nominal, tenor, bunga_persen (flat per bulan, mis. 1 atau 1,5),
 * periode_angsuran_pertama (YYYY-MM), angsuran_terbayar, sisa_pokok, tanggal_cair.
 * Opsional: no_pinjaman_lama, keperluan.
 *
 * Jadwal dibentuk ulang dengan rumus yang sama: pokok terbayar dibagi ke angsuran yang sudah dibayar,
 * sisa pokok ke angsuran sisanya (dibulatkan, selisih di angsuran terakhir), bunga flat dari nominal.
 * Angsuran terbayar dicatat sebagai satu pembayaran `migration`. Biaya admin tidak dicatat (sudah dipotong di sistem lama).
 */
class OpeningLoanImporter implements Importer
{
    public function __construct(
        private readonly LoanCalculator $calculator,
        private readonly LoanService $loans,
    ) {}

    public function requiredColumns(): array
    {
        return ['no_anggota', 'nominal', 'tenor', 'bunga_persen', 'periode_angsuran_pertama', 'angsuran_terbayar', 'sisa_pokok', 'tanggal_cair'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map(fn (array $row) => [
            'no_anggota' => CsvValue::memberNumber($row['no_anggota'] ?? ''),
            'no_pinjaman_lama' => trim($row['no_pinjaman_lama'] ?? '') ?: null,
            'nominal' => CsvValue::rupiah($row['nominal'] ?? ''),
            'tenor' => CsvValue::integer($row['tenor'] ?? '', -1),
            'bunga_bp' => CsvValue::basisPoints($row['bunga_persen'] ?? ''),
            'periode_angsuran_pertama' => CsvValue::period($row['periode_angsuran_pertama'] ?? ''),
            'angsuran_terbayar' => CsvValue::integer($row['angsuran_terbayar'] ?? '', -1),
            'sisa_pokok' => CsvValue::rupiah($row['sisa_pokok'] ?? ''),
            'tanggal_cair' => CsvValue::date($row['tanggal_cair'] ?? ''),
            'keperluan' => trim($row['keperluan'] ?? '') ?: 'Pinjaman dari sistem lama',
        ], $rows);

        $numberCounts = CsvValue::occurrences(array_column($inputs, 'no_anggota'));
        $legacyCounts = CsvValue::occurrences(array_map(fn (array $input) => mb_strtolower((string) $input['no_pinjaman_lama']), $inputs));
        $existingLegacy = Loan::query()->whereIn('legacy_number', array_map(strval(...), array_keys($legacyCounts)))->pluck('legacy_number')
            ->map(fn (string $number) => mb_strtolower($number))->flip();
        $members = Member::query()->whereIn('member_number', array_keys($numberCounts))->get()->keyBy('member_number');
        $openLoans = Loan::query()
            ->whereIn('member_id', $members->pluck('id'))
            ->whereIn('status', [LoanStatus::Submitted, LoanStatus::Active])
            ->pluck('member_id')
            ->flip();

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['required', 'string'],
                'no_pinjaman_lama' => ['nullable', 'string', 'max:50'],
                'nominal' => ['required', 'integer', 'min:1', 'max:10000000000'],
                'tenor' => ['required', 'integer', 'min:1', 'max:120'],
                'bunga_bp' => ['required', 'integer', 'min:0', 'max:10000'],
                'periode_angsuran_pertama' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
                'angsuran_terbayar' => ['required', 'integer', 'min:0'],
                'sisa_pokok' => ['required', 'integer', 'min:1'],
                'tanggal_cair' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()],
                'keperluan' => ['string', 'max:255'],
            ], [
                ...array_fill_keys(['bunga_bp.required', 'bunga_bp.integer', 'bunga_bp.min', 'bunga_bp.max'], 'Bunga harus persen 0–100 dengan paling banyak dua desimal, mis. 1 atau 1,5.'),
                'periode_angsuran_pertama.regex' => 'Periode angsuran pertama harus berformat YYYY-MM.',
            ]);

            $errors = $validator->errors()->all();
            $number = $input['no_anggota'];
            /** @var Member|null $member */
            $member = $members->get($number);

            if ($number !== '' && $numberCounts[$number] > 1) {
                $errors[] = "Nomor anggota {$number} muncul lebih dari sekali di berkas; satu anggota hanya boleh punya satu pinjaman berjalan.";
            }
            $legacy = $input['no_pinjaman_lama'];
            if ($legacy !== null && $legacyCounts[mb_strtolower($legacy)] > 1) {
                $errors[] = "Nomor pinjaman lama {$legacy} muncul lebih dari sekali di berkas.";
            }
            if ($legacy !== null && $existingLegacy->has(mb_strtolower($legacy))) {
                $errors[] = "Nomor pinjaman lama {$legacy} sudah pernah diimpor.";
            }
            if ($number !== '' && $member === null) {
                $errors[] = "Nomor anggota {$number} tidak dikenal.";
            }
            if ($member !== null && $openLoans->has($member->id)) {
                $errors[] = "Anggota {$number} sudah punya pengajuan atau pinjaman berjalan.";
            }

            $schedule = $errors === [] ? $this->schedule($input, $errors) : null;

            $results[] = $errors === [] && $schedule !== null
                ? ['data' => [...$input, 'member_id' => $member?->id, 'schedule' => $schedule], 'errors' => []]
                : ['data' => null, 'errors' => array_values(array_unique($errors))];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        foreach ($rows as $row) {
            /** @var array{member_id: int, no_pinjaman_lama: string|null, nominal: int, tenor: int, bunga_bp: int, angsuran_terbayar: int, tanggal_cair: string, keperluan: string, schedule: list<array{number: int, period: string, principal: int, interest: int}>} $data */
            $data = $row->data;
            $disbursedAt = LocalDate::startOfDayUtc($data['tanggal_cair']);

            $loan = Loan::create([
                'number' => sprintf('PJM-L%d-%03d', $batch->id, $row->row_number),
                'member_id' => $data['member_id'],
                'amount' => $data['nominal'],
                'tenor' => $data['tenor'],
                'interest_rate_bp' => $data['bunga_bp'],
                'admin_fee' => 0,
                'purpose' => $data['keperluan'],
                'status' => LoanStatus::Active,
                'submitted_at' => $disbursedAt,
                'decided_at' => $disbursedAt,
                'disbursed_at' => $disbursedAt,
                'import_batch_id' => $batch->id,
                'legacy_number' => $data['no_pinjaman_lama'],
            ]);
            $loan->installments()->createMany($data['schedule']);
            $loan->load('installments');

            $paid = array_values($loan->installments->filter(fn (LoanInstallment $installment) => $installment->number <= $data['angsuran_terbayar'])->all());
            if ($paid !== []) {
                $this->loans->recordPayment(
                    $loan,
                    LoanPaymentType::Migration,
                    $paid,
                    array_sum(array_map(fn (LoanInstallment $installment) => $installment->principal, $paid)),
                    array_sum(array_map(fn (LoanInstallment $installment) => $installment->interest, $paid)),
                    "{$data['angsuran_terbayar']} angsuran terbayar di sistem lama",
                );
            }

            $row->update(['result_id' => $loan->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     * @return list<array{number: int, period: string, principal: int, interest: int}>|null
     */
    private function schedule(array $input, array &$errors): ?array
    {
        /** @var array{nominal: int, tenor: int, bunga_bp: int, periode_angsuran_pertama: string, angsuran_terbayar: int, sisa_pokok: int} $input */
        $paidCount = $input['angsuran_terbayar'];
        $unpaidCount = $input['tenor'] - $paidCount;
        $paidPrincipal = $input['nominal'] - $input['sisa_pokok'];

        if ($unpaidCount < 1) {
            $errors[] = 'Angsuran terbayar harus kurang dari tenor; pinjaman yang sudah lunas tidak perlu dimigrasi.';

            return null;
        }
        if ($paidPrincipal < 0) {
            $errors[] = 'Sisa pokok tidak boleh lebih besar dari nominal pinjaman.';

            return null;
        }
        if (($paidCount === 0) !== ($paidPrincipal === 0)) {
            $errors[] = $paidCount === 0
                ? 'Belum ada angsuran terbayar, jadi sisa pokok harus sama dengan nominal.'
                : 'Ada angsuran terbayar, jadi sisa pokok harus lebih kecil dari nominal.';

            return null;
        }

        $paid = $paidCount === 0 ? [] : $this->calculator->splitPrincipal($paidPrincipal, $paidCount);
        $unpaid = $this->calculator->splitPrincipal($input['sisa_pokok'], $unpaidCount);
        if ($paid === null || $unpaid === null) {
            $errors[] = 'Pokok tidak dapat dibagi rata ke angsuran dengan pembulatan yang berlaku; periksa nominal, sisa pokok, dan angsuran terbayar.';

            return null;
        }

        return $this->calculator->schedule(
            [...$paid, ...$unpaid],
            LoanCalculator::percentOf($input['nominal'], $input['bunga_bp']),
            $input['periode_angsuran_pertama'],
        );
    }
}
