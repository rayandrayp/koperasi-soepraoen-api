<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\MemberStatus;
use App\Enums\SalaryTopupStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\BusinessException;
use App\Imports\CsvReader;
use App\Imports\CsvValue;
use App\Models\Member;
use App\Models\SalaryTopupBatch;
use App\Models\SalaryTopupItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Top-up potong gaji: unggah CSV keuangan → batch draft tervalidasi → rekonsiliasi → konfirmasi.
 * Saldo hanya bertambah saat konfirmasi. Satu batch utama terkonfirmasi per periode (periode terkunci);
 * batch susulan berlabel boleh sesudahnya, tetapi satu anggota hanya sekali dikredit per periode.
 */
class SalaryTopupService
{
    public const MAX_AMOUNT = 10_000_000;

    public const COLUMNS = ['periode', 'no_anggota', 'nama', 'unit_kerja', 'nominal_potong'];

    private const MONTHS = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 5 => 'Mei', 6 => 'Juni',
        7 => 'Juli', 8 => 'Agustus', 9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public function __construct(
        private readonly CsvReader $csv,
        private readonly WalletLedger $wallets,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Periode yang dapat dipilih: 2 bulan lalu s.d. bulan depan (zona waktu toko).
     *
     * @return list<string>
     */
    public static function selectablePeriods(): array
    {
        $now = CarbonImmutable::now((string) config('koperasi.timezone'))->startOfMonth();

        return array_map(fn (int $offset) => $now->addMonths($offset)->format('Y-m'), [-2, -1, 0, 1]);
    }

    public static function periodName(string $period): string
    {
        [$year, $month] = array_map('intval', explode('-', $period) + [1 => 0]);

        return isset(self::MONTHS[$month]) ? self::MONTHS[$month].' '.$year : $period;
    }

    public function create(string $period, ?string $label, UploadedFile $file, User $user): SalaryTopupBatch
    {
        $parsed = $this->csv->read((string) $file->getRealPath());

        $missing = array_diff(self::COLUMNS, $parsed['headers']);
        if ($missing !== []) {
            throw ValidationException::withMessages(['file' => ['Kolom wajib tidak ada: '.implode(', ', $missing).'.']]);
        }

        $mainConfirmed = SalaryTopupBatch::query()->where('period', $period)->whereNull('label')
            ->where('status', SalaryTopupStatus::Confirmed->value)->exists();

        if ($label === null && $mainConfirmed) {
            throw new BusinessException(ErrorCode::PeriodAlreadyConfirmed, 'Top-up periode '.self::periodName($period).' sudah dikonfirmasi. Gunakan batch susulan berlabel untuk anggota yang terlewat.', 409);
        }

        if ($label !== null && ! $mainConfirmed) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Batch susulan hanya untuk periode yang batch utamanya sudah dikonfirmasi.', 422, [
                'label' => ['Kosongkan label untuk batch utama periode ini.'],
            ]);
        }

        $results = $this->validate($period, array_column($parsed['rows'], 'values'));
        $valid = array_filter($results, fn (array $result) => $result['errors'] === []);
        $invalid = array_filter($results, fn (array $result) => $result['errors'] !== []);

        return DB::transaction(function () use ($period, $label, $file, $user, $parsed, $results, $valid, $invalid) {
            // Unggah ulang menggantikan draft lama untuk periode dan jenis batch yang sama.
            SalaryTopupBatch::query()
                ->where('period', $period)
                ->where('status', SalaryTopupStatus::Draft->value)
                ->when($label === null, fn ($q) => $q->whereNull('label'), fn ($q) => $q->whereNotNull('label'))
                ->update(['status' => SalaryTopupStatus::Cancelled->value, 'cancelled_at' => now()]);

            $batch = SalaryTopupBatch::create([
                'period' => $period,
                'label' => $label,
                'status' => SalaryTopupStatus::Draft,
                'original_filename' => $file->getClientOriginalName(),
                'file_hash' => hash_file('sha256', (string) $file->getRealPath()),
                'total_rows' => count($results),
                'valid_rows' => count($valid),
                'invalid_rows' => count($invalid),
                'total_credit' => array_sum(array_column($valid, 'amount')),
                'total_invalid_amount' => array_sum(array_map(fn (array $result) => $result['amount'] ?? 0, $invalid)),
                'created_by' => $user->id,
            ]);

            $records = [];
            foreach ($parsed['rows'] as $index => $row) {
                $result = $results[$index];
                $records[] = [
                    'salary_topup_batch_id' => $batch->id,
                    'row_number' => $row['line'],
                    'raw' => json_encode($row['values'], JSON_THROW_ON_ERROR),
                    'member_id' => $result['member_id'],
                    'amount' => $result['amount'],
                    'is_valid' => $result['errors'] === [],
                    'errors' => $result['errors'] === [] ? null : json_encode($result['errors'], JSON_THROW_ON_ERROR),
                    'warnings' => $result['warnings'] === [] ? null : json_encode($result['warnings'], JSON_THROW_ON_ERROR),
                ];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                SalaryTopupItem::query()->insert($chunk);
            }

            return $batch;
        });
    }

    /**
     * Mengkredit saldo setiap baris valid. Ditolak bila dana diterima kurang dari total kredit.
     * Pengulangan dengan Idempotency-Key dan dana yang sama mengembalikan batch yang sama.
     *
     * @return array{0: SalaryTopupBatch, 1: bool} batch dan apakah ini hasil pengulangan
     */
    public function confirm(SalaryTopupBatch $batch, int $fundsReceived, User $user, string $idempotencyKey): array
    {
        try {
            return DB::transaction(function () use ($batch, $fundsReceived, $user, $idempotencyKey) {
                /** @var SalaryTopupBatch $locked */
                $locked = SalaryTopupBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === SalaryTopupStatus::Confirmed && $locked->idempotency_key === $idempotencyKey) {
                    if ($locked->funds_received !== $fundsReceived) {
                        throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai dengan dana diterima yang berbeda.', 422);
                    }

                    return [$locked, true];
                }

                match ($locked->status) {
                    SalaryTopupStatus::Confirmed => throw new BusinessException(ErrorCode::ImportAlreadyCommitted, 'Batch ini sudah dikonfirmasi.', 409),
                    SalaryTopupStatus::Cancelled => throw new BusinessException(ErrorCode::ImportCancelled, 'Batch ini sudah dibatalkan.', 409),
                    SalaryTopupStatus::Draft => null,
                };

                /** @var Collection<int, SalaryTopupItem> $items */
                $items = $locked->items()->where('is_valid', true)->reorder('member_id')->get();

                if ($items->isEmpty()) {
                    throw new BusinessException(ErrorCode::ImportEmpty, 'Tidak ada baris valid untuk dikredit.', 422);
                }

                if ($fundsReceived < $locked->total_credit) {
                    throw new BusinessException(ErrorCode::ReconciliationMismatch, sprintf(
                        'Dana diterima (Rp %s) kurang dari total kredit saldo (Rp %s).',
                        number_format($fundsReceived, 0, ',', '.'),
                        number_format($locked->total_credit, 0, ',', '.'),
                    ), 422);
                }

                // Status diubah lebih dulu: indeks unik periode menyerialkan konfirmasi batch utama yang bersamaan.
                $locked->update([
                    'status' => SalaryTopupStatus::Confirmed,
                    'funds_received' => $fundsReceived,
                    'confirmed_by' => $user->id,
                    'confirmed_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                ]);

                $this->assertStillValid($locked, $items);
                $this->credit($locked, $items);

                $this->audit->record('salary_topup.confirmed', $locked, null, [
                    'period' => $locked->period,
                    'label' => $locked->label,
                    'credited_rows' => $items->count(),
                    'skipped_rows' => $locked->invalid_rows,
                    'total_credit' => $locked->total_credit,
                    'funds_received' => $fundsReceived,
                    'surplus' => $fundsReceived - $locked->total_credit,
                ]);

                return [$locked, false];
            });
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'main_confirmed_period')) {
                throw new BusinessException(ErrorCode::PeriodAlreadyConfirmed, 'Top-up periode '.self::periodName($batch->period).' sudah dikonfirmasi oleh batch lain.', 409);
            }
            if (str_contains($e->getMessage(), 'credited_period')) {
                throw new BusinessException(ErrorCode::ImportStale, 'Ada anggota yang baru saja dikredit untuk periode ini oleh batch lain. Unggah ulang berkas.', 409);
            }

            throw $e;
        }
    }

    public function cancel(SalaryTopupBatch $batch): SalaryTopupBatch
    {
        return DB::transaction(function () use ($batch) {
            /** @var SalaryTopupBatch $locked */
            $locked = SalaryTopupBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            match ($locked->status) {
                SalaryTopupStatus::Confirmed => throw new BusinessException(ErrorCode::ImportAlreadyCommitted, 'Batch yang sudah dikonfirmasi tidak dapat dibatalkan; koreksi lewat penyesuaian saldo.', 409),
                SalaryTopupStatus::Cancelled => throw new BusinessException(ErrorCode::ImportCancelled, 'Batch ini sudah dibatalkan.', 409),
                SalaryTopupStatus::Draft => null,
            };

            $locked->update(['status' => SalaryTopupStatus::Cancelled, 'cancelled_at' => now()]);

            return $locked;
        });
    }

    /**
     * CSV baris bermasalah: kolom asli + nomor baris + kesalahan, untuk diklarifikasi ke bagian keuangan.
     */
    public function invalidItemsCsv(SalaryTopupBatch $batch): string
    {
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['baris', ...self::COLUMNS, 'kesalahan'], ',', '"', '');

        foreach ($batch->items()->where('is_valid', false)->get() as $item) {
            fputcsv($stream, [
                $item->row_number,
                ...array_map(fn (string $column) => $item->raw[$column] ?? '', self::COLUMNS),
                implode('; ', $item->errors ?? []),
            ], ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<array{member_id: int|null, amount: int|null, errors: list<string>, warnings: list<string>}>
     */
    private function validate(string $period, array $rows): array
    {
        $numbers = array_map(fn (array $row) => mb_strtoupper(trim($row['no_anggota'] ?? '')), $rows);
        $counts = array_count_values(array_filter($numbers));
        $members = Member::query()->with('workUnit')->whereIn('member_number', array_keys($counts))->get()->keyBy('member_number');
        $credited = $this->creditedMembers($period, $members->map(fn (Member $member) => $member->id)->values()->all());

        $results = [];

        foreach ($rows as $index => $row) {
            $errors = [];
            $warnings = [];
            $number = $numbers[$index];
            /** @var Member|null $member */
            $member = $number === '' ? null : $members->get($number);
            $amount = CsvValue::rupiah($row['nominal_potong'] ?? '');
            $amount = is_int($amount) ? $amount : null;
            $rowPeriod = self::normalizePeriod($row['periode'] ?? '');

            if ($rowPeriod !== $period) {
                $errors[] = 'Periode baris ('.trim($row['periode'] ?? '').') berbeda dari periode yang dipilih ('.$period.').';
            }

            if ($number === '') {
                $errors[] = 'Nomor anggota kosong.';
            } elseif ($member === null) {
                $errors[] = "Nomor anggota {$number} tidak dikenal.";
            }

            if ($number !== '' && $counts[$number] > 1) {
                $errors[] = "Nomor anggota {$number} muncul lebih dari sekali di berkas.";
            }

            if ($amount === null || $amount <= 0) {
                $errors[] = 'Nominal potong harus angka rupiah bulat lebih dari 0.';
                $amount = null;
            } elseif ($amount > self::MAX_AMOUNT) {
                $errors[] = 'Nominal potong melebihi batas Rp '.number_format(self::MAX_AMOUNT, 0, ',', '.').'.';
            }

            if ($member !== null) {
                if ($member->status !== MemberStatus::Active) {
                    $errors[] = "Anggota {$number} nonaktif.";
                }
                if (isset($credited[$member->id])) {
                    $errors[] = "Anggota {$number} sudah menerima top-up periode ini.";
                }

                $name = trim($row['nama'] ?? '');
                if ($name !== '' && mb_strtolower($name) !== mb_strtolower($member->name)) {
                    $warnings[] = "Nama di berkas ({$name}) berbeda dengan data anggota ({$member->name}).";
                }
                $unit = trim($row['unit_kerja'] ?? '');
                if ($unit !== '' && mb_strtolower($unit) !== mb_strtolower($member->workUnit->name)) {
                    $warnings[] = "Unit kerja di berkas ({$unit}) berbeda dengan data anggota ({$member->workUnit->name}).";
                }
                if ($amount !== null && $member->salary_deduction_amount > 0 && $amount !== $member->salary_deduction_amount) {
                    $warnings[] = 'Nominal berbeda dengan potong gaji bulanan anggota (Rp '.number_format($member->salary_deduction_amount, 0, ',', '.').').';
                }
            }

            $results[] = [
                'member_id' => $member?->id,
                'amount' => $amount,
                'errors' => array_values(array_unique($errors)),
                'warnings' => $warnings,
            ];
        }

        return $results;
    }

    /**
     * Data bisa berubah sejak pratinjau (anggota dinonaktifkan, dikredit batch lain): baris valid harus tetap valid.
     *
     * @param  Collection<int, SalaryTopupItem>  $items
     */
    private function assertStillValid(SalaryTopupBatch $batch, Collection $items): void
    {
        $memberIds = $items->map(fn (SalaryTopupItem $item) => $item->member_id)->filter()->values()->all();
        $inactive = Member::query()->whereIn('id', $memberIds)->where('status', '!=', MemberStatus::Active->value)->pluck('member_number');
        $credited = $this->creditedMembers($batch->period, $memberIds);

        if ($inactive->isNotEmpty() || $credited !== []) {
            throw new BusinessException(
                ErrorCode::ImportStale,
                'Data anggota berubah sejak berkas diunggah (anggota dinonaktifkan atau sudah dikredit batch lain). Unggah ulang berkas.',
                409,
            );
        }
    }

    /**
     * @param  Collection<int, SalaryTopupItem>  $items  berurutan member_id
     */
    private function credit(SalaryTopupBatch $batch, Collection $items): void
    {
        $members = Member::query()->with('wallet')->whereIn('id', $items->pluck('member_id'))->get()->keyBy('id');
        $description = 'Top-up potong gaji '.self::periodName($batch->period).($batch->label === null ? '' : " ({$batch->label})");

        foreach ($items as $item) {
            /** @var Member $member */
            $member = $members->get($item->member_id);
            $transaction = $this->wallets->record($member->wallet, WalletTransactionType::TopupSalary, (int) $item->amount, $batch, $description);

            $item->update(['credited_period' => $batch->period, 'wallet_transaction_id' => $transaction->id]);
        }
    }

    /**
     * @param  array<int, int>  $memberIds
     * @return array<int, true>
     */
    private function creditedMembers(string $period, array $memberIds): array
    {
        if ($memberIds === []) {
            return [];
        }

        $ids = SalaryTopupItem::query()
            ->where('credited_period', $period)
            ->whereIn('member_id', $memberIds)
            ->pluck('member_id')
            ->map(fn (mixed $id) => (int) $id)
            ->all();

        return array_fill_keys($ids, true);
    }

    /**
     * "2026-12", "12/2026", "12-2026" → "2026-12".
     */
    private static function normalizePeriod(string $value): string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})[-\/](\d{1,2})$/', $value, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[1], (int) $m[2]);
        }
        if (preg_match('/^(\d{1,2})[-\/](\d{4})$/', $value, $m) === 1) {
            return sprintf('%04d-%02d', (int) $m[2], (int) $m[1]);
        }

        return $value;
    }
}
