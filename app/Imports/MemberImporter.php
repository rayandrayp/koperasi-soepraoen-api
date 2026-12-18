<?php

namespace App\Imports;

use App\Enums\MemberStatus;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\WorkUnit;
use App\Services\MemberService;
use App\Services\NumberSequence;
use App\Validation\MemberRules;
use Illuminate\Support\Facades\Validator;

/**
 * Impor anggota (migrasi dari sistem lama). Kolom: no_anggota (opsional; kosong = dibuat otomatis),
 * nama, unit_kerja, no_hp (opsional), tanggal_bergabung, potong_gaji (opsional), status (aktif/nonaktif, opsional).
 * Akun login dibuat tanpa password; admin menerbitkan password sementara lewat reset password.
 */
class MemberImporter implements Importer
{
    public function __construct(
        private readonly MemberService $members,
        private readonly NumberSequence $sequence,
    ) {}

    public function requiredColumns(): array
    {
        return ['nama', 'unit_kerja', 'tanggal_bergabung'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map($this->normalize(...), $rows);

        $numberCounts = array_count_values(array_filter(array_column($inputs, 'no_anggota')));
        $existingNumbers = Member::query()->whereIn('member_number', array_keys($numberCounts))->pluck('member_number')->flip();
        $inactiveUnits = WorkUnit::query()->whereIn('name', array_unique(array_column($inputs, 'unit_kerja')))
            ->where('is_active', false)->pluck('name')
            ->mapWithKeys(fn (string $name) => [mb_strtolower($name) => true]);

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['nullable', 'regex:'.MemberRules::NUMBER_PATTERN],
                'nama' => ['required', ...MemberRules::NAME],
                'unit_kerja' => ['required', 'string', 'max:100'],
                'no_hp' => MemberRules::PHONE,
                'tanggal_bergabung' => ['required', ...MemberRules::joinedAt()],
                'potong_gaji' => MemberRules::SALARY_DEDUCTION,
                'status' => ['in:aktif,nonaktif'],
            ]);

            $errors = $validator->errors()->all();
            $number = $input['no_anggota'];

            if ($number !== null && $numberCounts[$number] > 1) {
                $errors[] = "Nomor anggota {$number} muncul lebih dari sekali di berkas.";
            }
            if ($number !== null && $existingNumbers->has($number)) {
                $errors[] = "Nomor anggota {$number} sudah terdaftar.";
            }
            if ($inactiveUnits->has(mb_strtolower($input['unit_kerja']))) {
                $errors[] = "Unit kerja {$input['unit_kerja']} nonaktif.";
            }

            $results[] = $errors === []
                ? ['data' => $input, 'errors' => []]
                : ['data' => null, 'errors' => array_values(array_unique($errors))];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        // Nomor dari berkas didaftarkan dulu agar nomor otomatis tidak bertabrakan dengannya.
        foreach ($rows as $row) {
            $number = $row->data['no_anggota'] ?? null;
            if (is_string($number)) {
                $this->sequence->advanceTo(MemberService::SEQUENCE, MemberService::numberValue($number));
            }
        }

        foreach ($rows as $row) {
            /** @var array{no_anggota: string|null, nama: string, unit_kerja: string, no_hp: string|null, tanggal_bergabung: string, potong_gaji: int, status: string} $data */
            $data = $row->data;

            $result = $this->members->create([
                'member_number' => $data['no_anggota'],
                'name' => $data['nama'],
                'work_unit_id' => WorkUnit::query()->firstOrCreate(['name' => $data['unit_kerja']])->id,
                'phone' => $data['no_hp'],
                'joined_at' => $data['tanggal_bergabung'],
                'salary_deduction_amount' => $data['potong_gaji'],
                'status' => $data['status'] === 'nonaktif' ? MemberStatus::Inactive : MemberStatus::Active,
            ], withPassword: false);

            $row->update(['result_id' => $result['member']->id]);
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array{no_anggota: string|null, nama: string, unit_kerja: string, no_hp: string|null, tanggal_bergabung: string, potong_gaji: int|string, status: string}
     */
    private function normalize(array $row): array
    {
        $number = mb_strtoupper(trim($row['no_anggota'] ?? ''));
        $status = mb_strtolower(trim($row['status'] ?? ''));

        return [
            'no_anggota' => $number === '' ? null : $number,
            'nama' => preg_replace('/\s+/', ' ', trim($row['nama'] ?? '')) ?? '',
            'unit_kerja' => trim($row['unit_kerja'] ?? ''),
            'no_hp' => CsvValue::phone($row['no_hp'] ?? ''),
            'tanggal_bergabung' => CsvValue::date($row['tanggal_bergabung'] ?? ''),
            'potong_gaji' => ($row['potong_gaji'] ?? '') === '' ? 0 : CsvValue::rupiah($row['potong_gaji']),
            'status' => $status === '' ? 'aktif' : $status,
        ];
    }
}
