<?php

namespace App\Imports;

use App\Enums\WalletTransactionType;
use App\Http\Support\LocalDate;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\WalletTransaction;
use App\Services\WalletLedger;
use Illuminate\Support\Facades\Validator;

/**
 * Impor saldo awal dari sistem lama. Kolom: no_anggota, saldo, tanggal_cutoff.
 * Satu anggota hanya sekali mendapat saldo awal; koreksi sesudahnya lewat penyesuaian admin.
 * Saldo 0 sah tetapi tidak membuat mutasi.
 */
class OpeningBalanceImporter implements Importer
{
    public function __construct(private readonly WalletLedger $ledger) {}

    public function requiredColumns(): array
    {
        return ['no_anggota', 'saldo', 'tanggal_cutoff'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map(fn (array $row) => [
            'no_anggota' => mb_strtoupper(trim($row['no_anggota'] ?? '')),
            'saldo' => CsvValue::rupiah($row['saldo'] ?? ''),
            'tanggal_cutoff' => CsvValue::date($row['tanggal_cutoff'] ?? ''),
        ], $rows);

        $numberCounts = array_count_values(array_filter(array_column($inputs, 'no_anggota')));
        $members = Member::query()->with('wallet')->whereIn('member_number', array_keys($numberCounts))->get()->keyBy('member_number');
        $hasOpening = WalletTransaction::query()
            ->where('type', WalletTransactionType::OpeningBalance->value)
            ->whereIn('wallet_id', $members->map(fn (Member $member) => $member->wallet->id)->values())
            ->pluck('wallet_id')
            ->flip();

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['required', 'string'],
                'saldo' => ['required', 'integer', 'min:0', 'max:1000000000'],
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
            if ($member !== null && $hasOpening->has($member->wallet->id)) {
                $errors[] = "Anggota {$number} sudah punya saldo awal; koreksi lewat penyesuaian saldo.";
            }

            $results[] = $errors === []
                ? ['data' => [...$input, 'member_id' => $member?->id], 'errors' => []]
                : ['data' => null, 'errors' => array_values(array_unique($errors))];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        $members = Member::query()->with('wallet')->whereIn('id', array_map(fn ($row) => $row->data['member_id'] ?? 0, $rows))->get()->keyBy('id');

        foreach ($rows as $row) {
            /** @var array{no_anggota: string, saldo: int, tanggal_cutoff: string, member_id: int} $data */
            $data = $row->data;

            if ($data['saldo'] === 0) {
                continue;
            }

            /** @var Member $member */
            $member = $members[$data['member_id']];
            $transaction = $this->ledger->record(
                $member->wallet,
                WalletTransactionType::OpeningBalance,
                $data['saldo'],
                $batch,
                "Saldo awal dari sistem lama per {$data['tanggal_cutoff']}",
            );

            $row->update(['result_id' => $transaction->id]);
        }
    }
}
