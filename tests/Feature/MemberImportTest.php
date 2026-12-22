<?php

use App\Enums\Role;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\WorkUnit;
use Illuminate\Http\UploadedFile;

const MEMBER_HEADER = "no_anggota,nama,unit_kerja,no_hp,tanggal_bergabung,potong_gaji,status\n";

const MEMBER_USIPA_HEADER = "no_anggota,nama,unit_kerja,tanggal_bergabung,id_pelanggan_usipa,pangkat,satker,status_keanggotaan\n";

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Admin));
    WorkUnit::factory()->create(['name' => 'Farmasi']);
});

function uploadMembers(string $csv): ImportBatch
{
    $id = test()->post('/api/v1/imports/members', ['file' => UploadedFile::fake()->createWithContent('anggota.csv', $csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

it('mengimpor anggota dengan NRP dari berkas sebagai nomor anggota dan username', function () {
    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        '11960012340001,Budi Santoso,Laboratorium,+62 812-3456-7890,15/01/2020,"Rp 300.000",',
        '31 050,Dewi Lestari,Farmasi,081234567891,2021-02-01,250000,aktif',
        '7,Siti Aminah,Farmasi,,2019-07-10,,nonaktif',
    ]));
    expect($batch->valid_rows)->toBe(3);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();

    $budi = Member::query()->where('name', 'Budi Santoso')->with('workUnit', 'user')->sole();
    expect($budi->member_number)->toBe('11960012340001')
        ->and($budi->user->username)->toBe('11960012340001')
        ->and($budi->phone)->toBe('081234567890')
        ->and($budi->joined_at->toDateString())->toBe('2020-01-15')
        ->and($budi->salary_deduction_amount)->toBe(300000)
        ->and($budi->workUnit->name)->toBe('Laboratorium')
        ->and($budi->membership_status->value)->toBe('active')
        ->and($budi->user->password)->toBeNull()
        ->and($budi->user->hasRole('anggota'))->toBeTrue();

    expect(Member::query()->where('member_number', '31050')->sole()->name)->toBe('Dewi Lestari');
    $siti = Member::query()->where('member_number', '7')->with('user')->sole();
    expect($siti->status->value)->toBe('inactive')
        ->and($siti->user->is_active)->toBeFalse();
});

it('mengimpor ID Pelanggan USIPA, pangkat, satker, dan status keanggotaan', function () {
    $serka = Rank::factory()->create(['name' => 'Serka']);
    $satker = Satker::factory()->create(['name' => 'Rumkit Tk II']);

    $batch = uploadMembers(MEMBER_USIPA_HEADER.implode("\n", [
        '21001,Budi Santoso,Farmasi,2020-01-01,PLG-0001,serka,RUMKIT TK II,Pensiun',
        '21002,Dewi Lestari,Farmasi,2020-01-01,,,,meninggal dunia',
    ]));
    expect($batch->valid_rows)->toBe(2);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();

    $budi = Member::query()->where('member_number', '21001')->sole();
    expect($budi->usipa_customer_id)->toBe('PLG-0001')
        ->and($budi->rank_id)->toBe($serka->id)
        ->and($budi->satker_id)->toBe($satker->id)
        ->and($budi->membership_status->value)->toBe('retired')
        ->and($budi->status->value)->toBe('active');

    $dewi = Member::query()->where('member_number', '21002')->with('user')->sole();
    expect($dewi->membership_status->value)->toBe('deceased')
        ->and($dewi->status->value)->toBe('inactive')
        ->and($dewi->user->is_active)->toBeFalse();
});

it('akun hasil impor belum bisa login sampai admin reset password', function () {
    $batch = uploadMembers(MEMBER_HEADER.'31010,Dewi Lestari,Farmasi,,2021-02-01,0,');
    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();
    $member = Member::query()->where('member_number', '31010')->sole();

    $this->getJson("/api/v1/members/{$member->id}")->assertJsonPath('data.account.has_password', false);
    $password = $this->postJson("/api/v1/members/{$member->id}/reset-password")->json('data.temporary_password');
    auth()->guard('web')->logout();

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/v1/auth/login', ['username' => '31010', 'password' => ''])->assertUnprocessable();
    $this->postJson('/api/v1/auth/login', ['username' => '31010', 'password' => 'apa-saja'])->assertStatus(401);
    $this->postJson('/api/v1/auth/login', ['username' => '31010', 'password' => $password])
        ->assertOk()
        ->assertJsonPath('data.must_change_password', true);
});

it('mendeteksi setiap jenis baris anggota bermasalah', function () {
    Member::factory()->create(['member_number' => '1001']);
    WorkUnit::factory()->create(['name' => 'Gudang Lama', 'is_active' => false]);

    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        '1002,Dewi Lestari,Farmasi,,2021-02-01,0,',
        '1002,Dewi Ganda,Farmasi,,2021-02-01,0,',
        '1001,Sudah Ada,Farmasi,,2021-02-01,0,',
        'SPR-0001,Format Salah,Farmasi,,2021-02-01,0,',
        '1003,Budi 2,Farmasi,,2021-02-01,0,',
        '1004,Budi Santoso,Farmasi,0812,2021-02-01,0,',
        '1005,Budi Santoso,Farmasi,,31-31-2021,0,',
        '1006,Budi Santoso,Farmasi,,2021-02-01,250500,',
        '1007,Budi Santoso,Farmasi,,2021-02-01,0,keluar',
        '1008,Budi Santoso,Gudang Lama,,2021-02-01,0,',
        ',Tanpa NRP,Farmasi,,2021-02-01,0,',
        '1234567890123456789,Terlalu Panjang,Farmasi,,2021-02-01,0,',
    ]));

    $errors = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['row_number'] => implode(' | ', $row['errors'])]);

    expect($batch->valid_rows)->toBe(0)
        ->and($errors[2])->toContain('NRP 1002 muncul lebih dari sekali')
        ->and($errors[4])->toContain('NRP 1001 sudah terdaftar')
        ->and($errors[5])->toContain('NRP/No Anggota harus 1–18 angka')
        ->and($errors[6])->toContain('Nama hanya boleh berisi huruf')
        ->and($errors[7])->toContain('Nomor HP harus diawali 08')
        ->and($errors[8])->toContain('Tanggal bergabung harus berformat Y-m-d')
        ->and($errors[9])->toContain('Potong gaji harus kelipatan 1000')
        ->and($errors[10])->toContain('Status harus salah satu dari: aktif, nonaktif')
        ->and($errors[11])->toContain('Unit kerja Gudang Lama nonaktif')
        ->and($errors[12])->toContain('NRP/No Anggota wajib diisi')
        ->and($errors[13])->toContain('NRP/No Anggota harus 1–18 angka');
});

it('mendeteksi baris bermasalah pada kolom USIPA', function () {
    Member::factory()->create(['usipa_customer_id' => 'PLG-9']);
    Rank::factory()->create(['name' => 'Kapten', 'is_active' => false]);

    $batch = uploadMembers(MEMBER_USIPA_HEADER.implode("\n", [
        '2001,Budi Santoso,Farmasi,2020-01-01,PLG-1,,,',
        '2002,Dewi Lestari,Farmasi,2020-01-01,PLG-1,,,',
        '2003,Siti Aminah,Farmasi,2020-01-01,PLG-9,,,',
        '2004,Rina Wati,Farmasi,2020-01-01,,Jenderal,,',
        '2005,Rina Wati,Farmasi,2020-01-01,,Kapten,,',
        '2006,Rina Wati,Farmasi,2020-01-01,,,Satker Tidak Ada,',
        '2007,Rina Wati,Farmasi,2020-01-01,,,,keluar',
    ]));

    $errors = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['row_number'] => implode(' | ', $row['errors'])]);

    expect($batch->valid_rows)->toBe(0)
        ->and($errors[2])->toContain('ID Pelanggan USIPA PLG-1 muncul lebih dari sekali')
        ->and($errors[4])->toContain('ID Pelanggan USIPA PLG-9 sudah terdaftar')
        ->and($errors[5])->toContain('Pangkat Jenderal tidak ada di master pangkat')
        ->and($errors[6])->toContain('Pangkat Kapten tidak ada di master pangkat')
        ->and($errors[7])->toContain('Satker Satker Tidak Ada tidak ada di master satker')
        ->and($errors[8])->toContain('Status keanggotaan harus salah satu dari');
});

it('menilai tanggal_bergabung dengan hari WIB, bukan UTC (AR-17)', function () {
    // 18 Des 02.00 WIB = 17 Des 19.00 UTC.
    $this->travelTo('2026-12-17 19:00:00');
    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        '501,Hari Ini,Farmasi,,2026-12-18,,',
        '502,Besok Saja,Farmasi,,2026-12-19,,',
    ]));

    $rows = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->json('data'))->values();

    expect($rows[0]['errors'])->toBe([])
        ->and(implode(' | ', $rows[1]['errors']))->toContain('Tanggal bergabung tidak boleh melewati 2026-12-18');
});
