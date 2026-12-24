<?php

namespace App\Imports;

use App\Enums\StoreCreditPaymentType;
use App\Enums\StoreCreditStatus;
use App\Http\Support\LocalDate;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\StoreCredit;
use App\Models\StoreCreditInstallment;
use App\Services\LoanCalculator;
use App\Services\StoreCreditService;
use Illuminate\Support\Facades\Validator;

/**
 * Impor kredit belanja berjalan dari sistem PUSKOPAD (posisi 31 Desember 2026).
 * Kolom wajib: no_anggota, tanggal_kredit, nominal, tenor, jasa_persen (flat per bulan dari pokok, mis. 1 atau 1,5),
 * periode_angsuran_pertama (YYYY-MM), angsuran_terbayar, sisa_pokok. Opsional: no_kredit_lama.
 *
 * Jadwal dibentuk ulang dengan rumus kredit belanja: pokok terbayar dibagi ke angsuran yang sudah dibayar, sisa pokok
 * ke angsuran sisanya (dibulatkan, selisih di angsuran terakhir), jasa flat dari nominal. Angsuran terbayar dicatat
 * sebagai satu pembayaran `migration`. Limit kredit tidak diperiksa; satu anggota boleh punya beberapa kredit.
 */
class OpeningStoreCreditImporter implements Importer
{
    public function __construct(
        private readonly LoanCalculator $calculator,
        private readonly StoreCreditService $credits,
    ) {}

    public function requiredColumns(): array
    {
        return ['no_anggota', 'tanggal_kredit', 'nominal', 'tenor', 'jasa_persen', 'periode_angsuran_pertama', 'angsuran_terbayar', 'sisa_pokok'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map(fn (array $row) => [
            'no_anggota' => CsvValue::memberNumber($row['no_anggota'] ?? ''),
            'no_kredit_lama' => trim($row['no_kredit_lama'] ?? '') ?: null,
            'tanggal_kredit' => CsvValue::date($row['tanggal_kredit'] ?? ''),
            'nominal' => CsvValue::rupiah($row['nominal'] ?? ''),
            'tenor' => CsvValue::integer($row['tenor'] ?? '', -1),
            'jasa_bp' => CsvValue::basisPoints($row['jasa_persen'] ?? ''),
            'periode_angsuran_pertama' => CsvValue::period($row['periode_angsuran_pertama'] ?? ''),
            'angsuran_terbayar' => CsvValue::integer($row['angsuran_terbayar'] ?? '', -1),
            'sisa_pokok' => CsvValue::rupiah($row['sisa_pokok'] ?? ''),
        ], $rows);

        $members = Member::query()->whereIn('member_number', array_unique(array_column($inputs, 'no_anggota')))->get()->keyBy('member_number');
        $legacyCounts = CsvValue::occurrences(array_map(fn (array $input) => mb_strtolower((string) $input['no_kredit_lama']), $inputs));
        $imported = StoreCredit::query()->whereNotNull('import_batch_id')->get(['member_id', 'legacy_number', 'created_at', 'amount', 'tenor']);
        $existingLegacy = $imported->map(fn (StoreCredit $credit) => mb_strtolower((string) $credit->legacy_number))->filter()->flip();
        // Kredit tanpa nomor lama dikenali dari anggota, tanggal, nominal, dan tenornya.
        $existingUnnumbered = $imported->mapWithKeys(fn (StoreCredit $credit) => [self::fingerprint($credit->member_id, $credit->created_at->setTimezone((string) config('koperasi.timezone'))->toDateString(), $credit->amount, $credit->tenor) => true]);

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['required', 'string'],
                'no_kredit_lama' => ['nullable', 'string', 'max:50'],
                'tanggal_kredit' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()],
                'nominal' => ['required', 'integer', 'min:1', 'max:10000000000'],
                'tenor' => ['required', 'integer', 'min:1', 'max:60'],
                'jasa_bp' => ['required', 'integer', 'min:0', 'max:10000'],
                'periode_angsuran_pertama' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
                'angsuran_terbayar' => ['required', 'integer', 'min:0'],
                'sisa_pokok' => ['required', 'integer', 'min:1'],
            ], [
                ...array_fill_keys(['jasa_bp.required', 'jasa_bp.integer', 'jasa_bp.min', 'jasa_bp.max'], 'Jasa harus persen 0–100 dengan paling banyak dua desimal, mis. 1 atau 1,5.'),
                'periode_angsuran_pertama.regex' => 'Periode angsuran pertama harus berformat YYYY-MM.',
            ]);

            $errors = $validator->errors()->all();
            $number = $input['no_anggota'];
            /** @var Member|null $member */
            $member = $members->get($number);
            $legacy = $input['no_kredit_lama'];

            if ($number !== '' && $member === null) {
                $errors[] = "Nomor anggota {$number} tidak dikenal.";
            }
            if ($legacy !== null && $legacyCounts[mb_strtolower($legacy)] > 1) {
                $errors[] = "Nomor kredit lama {$legacy} muncul lebih dari sekali di berkas.";
            }
            if ($legacy !== null && $existingLegacy->has(mb_strtolower($legacy))) {
                $errors[] = "Nomor kredit lama {$legacy} sudah pernah diimpor.";
            }
            if ($legacy === null && $member !== null && $existingUnnumbered->has(self::fingerprint($member->id, $input['tanggal_kredit'], $input['nominal'], $input['tenor']))) {
                $errors[] = "Kredit anggota {$number} dengan tanggal, nominal, dan tenor ini sudah pernah diimpor. Isi no_kredit_lama bila memang kredit lain.";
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
            /** @var array{member_id: int, no_kredit_lama: string|null, tanggal_kredit: string, nominal: int, tenor: int, jasa_bp: int, angsuran_terbayar: int, schedule: list<array{number: int, period: string, principal: int, interest: int}>} $data */
            $data = $row->data;
            $creditedAt = LocalDate::startOfDayUtc($data['tanggal_kredit']);

            $credit = StoreCredit::create([
                'number' => sprintf('KRD-L%d-%03d', $batch->id, $row->row_number),
                'member_id' => $data['member_id'],
                'sale_id' => null,
                'amount' => $data['nominal'],
                'tenor' => $data['tenor'],
                'service_rate_bp' => $data['jasa_bp'],
                'total_service' => array_sum(array_column($data['schedule'], 'interest')),
                'status' => StoreCreditStatus::Active,
                'import_batch_id' => $batch->id,
                'legacy_number' => $data['no_kredit_lama'],
                'created_at' => $creditedAt,
            ]);
            $credit->installments()->createMany(array_map(fn (array $installment) => [
                'number' => $installment['number'],
                'period' => $installment['period'],
                'principal' => $installment['principal'],
                'service' => $installment['interest'],
            ], $data['schedule']));
            $credit->load('installments');

            $paid = array_values($credit->installments->filter(fn (StoreCreditInstallment $installment) => $installment->number <= $data['angsuran_terbayar'])->all());
            if ($paid !== []) {
                $this->credits->recordPayment($credit, StoreCreditPaymentType::Migration, $paid, "{$data['angsuran_terbayar']} angsuran terbayar di PUSKOPAD");
            }

            $row->update(['result_id' => $credit->id]);
        }
    }

    private static function fingerprint(int $memberId, ?string $date, int|string $amount, int|string $tenor): string
    {
        return "{$memberId}|{$date}|{$amount}|{$tenor}";
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $errors
     * @return list<array{number: int, period: string, principal: int, interest: int}>|null
     */
    private function schedule(array $input, array &$errors): ?array
    {
        /** @var array{nominal: int, tenor: int, jasa_bp: int, periode_angsuran_pertama: string, angsuran_terbayar: int, sisa_pokok: int} $input */
        $paidCount = $input['angsuran_terbayar'];
        $unpaidCount = $input['tenor'] - $paidCount;
        $paidPrincipal = $input['nominal'] - $input['sisa_pokok'];

        if ($unpaidCount < 1) {
            $errors[] = 'Angsuran terbayar harus kurang dari tenor; kredit yang sudah lunas tidak perlu dimigrasi.';

            return null;
        }
        if ($paidPrincipal < 0) {
            $errors[] = 'Sisa pokok tidak boleh lebih besar dari nominal kredit.';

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
            LoanCalculator::percentOf($input['nominal'], $input['jasa_bp']),
            $input['periode_angsuran_pertama'],
        );
    }
}
