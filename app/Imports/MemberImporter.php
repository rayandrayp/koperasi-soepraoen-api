<?php

namespace App\Imports;

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\MemberService;
use App\Validation\MemberRules;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * Impor anggota (migrasi dari sistem lama). Kolom: no_anggota (NRP/NIP/No Anggota USIPA), nama, unit_kerja,
 * no_hp (opsional), tanggal_bergabung, potong_gaji (opsional), status (aktif/nonaktif, opsional),
 * id_pelanggan_usipa, pangkat, satker, status_keanggotaan (aktif/mutasi/pensiun/meninggal dunia) — keempatnya opsional.
 * Pangkat dan satker harus sudah ada di master. Akun login dibuat tanpa password; admin menerbitkan password sementara lewat reset password.
 */
class MemberImporter implements Importer
{
    private const MEMBERSHIP_LABELS = [
        'aktif' => MembershipStatus::Active,
        'mutasi' => MembershipStatus::Mutation,
        'pensiun' => MembershipStatus::Retired,
        'meninggal dunia' => MembershipStatus::Deceased,
        'meninggal' => MembershipStatus::Deceased,
    ];

    public function __construct(private readonly MemberService $members) {}

    public function requiredColumns(): array
    {
        return ['no_anggota', 'nama', 'unit_kerja', 'tanggal_bergabung'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map($this->normalize(...), $rows);

        $numberCounts = CsvValue::occurrences(array_column($inputs, 'no_anggota'));
        $existingNumbers = Member::query()->whereIn('member_number', array_keys($numberCounts))->pluck('member_number')
            ->merge(User::query()->whereIn('username', array_keys($numberCounts))->pluck('username'))
            ->flip();
        $usipaCounts = CsvValue::occurrences(array_map(fn (array $input) => mb_strtolower((string) $input['id_pelanggan_usipa']), $inputs));
        $existingUsipa = Member::query()->whereIn('usipa_customer_id', array_map(strval(...), array_keys($usipaCounts)))->pluck('usipa_customer_id')
            ->map(fn (string $id) => mb_strtolower($id))->flip();
        $inactiveUnits = WorkUnit::query()->whereIn('name', array_unique(array_column($inputs, 'unit_kerja')))
            ->where('is_active', false)->pluck('name')
            ->mapWithKeys(fn (string $name) => [mb_strtolower($name) => true]);
        $ranks = self::keyedByLowerName(Rank::query()->where('is_active', true)->pluck('id', 'name'));
        $satkers = self::keyedByLowerName(Satker::query()->where('is_active', true)->pluck('id', 'name'));

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'no_anggota' => ['required', 'regex:'.MemberRules::NUMBER_PATTERN],
                'nama' => ['required', ...MemberRules::NAME],
                'unit_kerja' => ['required', 'string', 'max:100'],
                'no_hp' => MemberRules::PHONE,
                'tanggal_bergabung' => ['required', ...MemberRules::joinedAt()],
                'potong_gaji' => MemberRules::SALARY_DEDUCTION,
                'status' => ['in:aktif,nonaktif'],
                'id_pelanggan_usipa' => MemberRules::USIPA_CUSTOMER_ID,
                'status_keanggotaan' => ['in:'.implode(',', array_keys(self::MEMBERSHIP_LABELS))],
            ]);

            $errors = $validator->errors()->all();
            $number = $input['no_anggota'];
            $usipa = $input['id_pelanggan_usipa'];

            if ($number !== null && $numberCounts[$number] > 1) {
                $errors[] = "NRP {$number} muncul lebih dari sekali di berkas.";
            }
            if ($number !== null && preg_match('/^\d{15}000$/', $number) === 1) {
                // Excel hanya menyimpan 15 digit; nomor urut NIP 18 digit dimulai dari 001.
                $errors[] = "NRP {$number} berakhiran 000: kemungkinan dibulatkan Excel. Format kolom no_anggota sebagai Teks, lalu isi ulang.";
            }
            if ($number !== null && $existingNumbers->has($number)) {
                $errors[] = "NRP {$number} sudah terdaftar.";
            }
            if ($usipa !== null && $usipaCounts[mb_strtolower($usipa)] > 1) {
                $errors[] = "ID Pelanggan USIPA {$usipa} muncul lebih dari sekali di berkas.";
            }
            if ($usipa !== null && $existingUsipa->has(mb_strtolower($usipa))) {
                $errors[] = "ID Pelanggan USIPA {$usipa} sudah terdaftar.";
            }
            if ($inactiveUnits->has(mb_strtolower($input['unit_kerja']))) {
                $errors[] = "Unit kerja {$input['unit_kerja']} nonaktif.";
            }
            if ($input['pangkat'] !== null && ! $ranks->has(mb_strtolower($input['pangkat']))) {
                $errors[] = "Pangkat {$input['pangkat']} tidak ada di master pangkat.";
            }
            if ($input['satker'] !== null && ! $satkers->has(mb_strtolower($input['satker']))) {
                $errors[] = "Satker {$input['satker']} tidak ada di master satker.";
            }

            if ($errors !== []) {
                $results[] = ['data' => null, 'errors' => array_values(array_unique($errors))];

                continue;
            }

            $input['rank_id'] = $input['pangkat'] === null ? null : $ranks->get(mb_strtolower($input['pangkat']));
            $input['satker_id'] = $input['satker'] === null ? null : $satkers->get(mb_strtolower($input['satker']));
            $results[] = ['data' => $input, 'errors' => []];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        foreach ($rows as $row) {
            /** @var array{no_anggota: string, nama: string, unit_kerja: string, no_hp: string|null, tanggal_bergabung: string, potong_gaji: int, status: string, id_pelanggan_usipa: string|null, rank_id: int|null, satker_id: int|null, status_keanggotaan: string} $data */
            $data = $row->data;
            $membership = self::MEMBERSHIP_LABELS[$data['status_keanggotaan']];
            $inactive = $data['status'] === 'nonaktif' || $membership === MembershipStatus::Deceased;

            $result = $this->members->create([
                'member_number' => $data['no_anggota'],
                'usipa_customer_id' => $data['id_pelanggan_usipa'],
                'name' => $data['nama'],
                'rank_id' => $data['rank_id'],
                'work_unit_id' => WorkUnit::query()->firstOrCreate(['name' => $data['unit_kerja']])->id,
                'satker_id' => $data['satker_id'],
                'phone' => $data['no_hp'],
                'joined_at' => $data['tanggal_bergabung'],
                'salary_deduction_amount' => $data['potong_gaji'],
                'status' => $inactive ? MemberStatus::Inactive : MemberStatus::Active,
                'membership_status' => $membership,
            ], withPassword: false);

            $row->update(['result_id' => $result['member']->id]);
        }
    }

    /**
     * @param  Collection<string, int>  $idsByName
     * @return Collection<string, int>
     */
    private static function keyedByLowerName(Collection $idsByName): Collection
    {
        return $idsByName->mapWithKeys(fn (int $id, string $name) => [mb_strtolower($name) => $id]);
    }

    /**
     * @param  array<string, string>  $row
     * @return array{no_anggota: string|null, nama: string, unit_kerja: string, no_hp: string|null, tanggal_bergabung: string, potong_gaji: int|string, status: string, id_pelanggan_usipa: string|null, pangkat: string|null, satker: string|null, status_keanggotaan: string}
     */
    private function normalize(array $row): array
    {
        $number = CsvValue::memberNumber($row['no_anggota'] ?? '');
        $status = mb_strtolower(trim($row['status'] ?? ''));
        $membership = mb_strtolower(preg_replace('/\s+/', ' ', trim($row['status_keanggotaan'] ?? '')) ?? '');

        return [
            'no_anggota' => $number === '' ? null : $number,
            'nama' => preg_replace('/\s+/', ' ', trim($row['nama'] ?? '')) ?? '',
            'unit_kerja' => trim($row['unit_kerja'] ?? ''),
            'no_hp' => CsvValue::phone($row['no_hp'] ?? ''),
            'tanggal_bergabung' => CsvValue::date($row['tanggal_bergabung'] ?? ''),
            'potong_gaji' => ($row['potong_gaji'] ?? '') === '' ? 0 : CsvValue::rupiah($row['potong_gaji']),
            'status' => $status === '' ? 'aktif' : $status,
            'id_pelanggan_usipa' => self::nullable($row['id_pelanggan_usipa'] ?? ''),
            'pangkat' => self::nullable($row['pangkat'] ?? ''),
            'satker' => self::nullable($row['satker'] ?? ''),
            'status_keanggotaan' => $membership === '' ? 'aktif' : $membership,
        ];
    }

    private static function nullable(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
