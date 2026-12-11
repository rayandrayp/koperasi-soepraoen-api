<?php

namespace App\Imports;

use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Http\Support\LocalDate;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\SavingsTransaction;
use App\Services\SavingsLedger;
use Illuminate\Support\Facades\Validator;

/**
 * Impor simpanan awal anggota lama dari sistem lama. Kolom: no_anggota, pokok, wajib, sukarela, tanggal_cutoff.
 * Tiap jenis hanya sekali mendapat saldo awal; nominal 0 sah tetapi tidak membuat mutasi.
 * Simpanan pokok ditolak bila anggota sudah punya simpanan pokok (mis. tercatat saat pendaftaran).
 */
class OpeningSavingsImporter implements Importer
{
    public function __construct(private readonly SavingsLedger $ledger) {}

    public function requiredColumns(): array
    {
        return ['no_anggota', 'pokok', 'wajib', 'sukarela', 'tanggal_cutoff'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map(fn (array $row) => [
            'no_anggota' => mb_strtoupper(trim($row['no_anggota'] ?? '')),
            'pokok' => CsvValue::rupiah($row['pokok'] ?? ''),
            'wajib' => CsvValue::rupiah($row['wajib'] ?? ''),
            'sukarela' => CsvValue::rupiah($row['sukarela'] ?? ''),
            'tanggal_cutoff' => CsvValue::date($row['tanggal_cutoff'] ?? ''),
        ], $rows);

        $numberCounts = array_count_values(array_filter(array_column($inputs, 'no_anggota')));
        $members = Member::query()->with('savingsAccount')->whereIn('member_number', array_keys($numberCounts))->get()->keyBy('member_number');
        $existing = SavingsTransaction::query()
            ->whereIn('savings_account_id', $members->map(fn (Member $member) => $member->savingsAccount->id)->values())
            ->where(fn ($query) => $query
                ->where('type', SavingsTransactionType::OpeningBalance->value)
                ->orWhere('kind', SavingKind::Pokok->value))
            ->get(['savings_account_id', 'kind'])
            ->map(fn (SavingsTransaction $transaction) => $transaction->savings_account_id.'|'.$transaction->kind->value)
            ->flip();

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['required', 'string'],
                'pokok' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'wajib' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'sukarela' => ['required', 'integer', 'min:0', 'max:1000000000'],
                'tanggal_cutoff' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()],
            ]);

            $errors = $validator->errors()->all();
            $number = $input['no_anggota'];
            /** @var Member|null $member */
            $member = $members->get($number);

            if ($number !== '' && $numberCounts[$number] > 1) {
                $errors[] = "Nomor anggota {$number} muncul lebih dari sekali di berkas.";
            }
            if ($number !== '' && $member === null) {
                $errors[] = "Nomor anggota {$number} tidak dikenal.";
            }
            if ($member !== null) {
                foreach (SavingKind::cases() as $kind) {
                    if (is_int($input[$kind->value]) && $input[$kind->value] > 0 && $existing->has($member->savingsAccount->id.'|'.$kind->value)) {
                        $errors[] = "Anggota {$number} sudah punya simpanan {$kind->value}; koreksi lewat mutasi koreksi.";
                    }
                }
            }

            $results[] = $errors === []
                ? ['data' => [
                    ...$input,
                    'total' => (int) $input['pokok'] + (int) $input['wajib'] + (int) $input['sukarela'],
                    'member_id' => $member?->id,
                ], 'errors' => []]
                : ['data' => null, 'errors' => array_values(array_unique($errors))];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        $members = Member::query()->with('savingsAccount')->whereIn('id', array_map(fn ($row) => $row->data['member_id'] ?? 0, $rows))->get()->keyBy('id');

        foreach ($rows as $row) {
            /** @var array{pokok: int, wajib: int, sukarela: int, tanggal_cutoff: string, member_id: int} $data */
            $data = $row->data;
            /** @var Member $member */
            $member = $members[$data['member_id']];

            foreach (SavingKind::cases() as $kind) {
                if ($data[$kind->value] === 0) {
                    continue;
                }

                $this->ledger->record(
                    $member->savingsAccount,
                    $kind,
                    SavingsTransactionType::OpeningBalance,
                    $data[$kind->value],
                    $batch,
                    "Simpanan {$kind->value} dari sistem lama per {$data['tanggal_cutoff']}",
                );
            }

            $row->update(['result_id' => $member->savingsAccount->id]);
        }
    }
}
