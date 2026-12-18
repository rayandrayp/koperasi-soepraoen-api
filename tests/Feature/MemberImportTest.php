<?php

use App\Enums\Role;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\WorkUnit;
use Illuminate\Http\UploadedFile;

const MEMBER_HEADER = "no_anggota,nama,unit_kerja,no_hp,tanggal_bergabung,potong_gaji,status\n";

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

it('mengimpor anggota dengan nomor dari berkas dan nomor otomatis tanpa bentrok', function () {
    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        ',Budi Santoso,Laboratorium,+62 812-3456-7890,15/01/2020,"Rp 300.000",',
        'spr-0050,Dewi Lestari,Farmasi,081234567891,2021-02-01,250000,aktif',
        'SPR-0007,Siti Aminah,Farmasi,,2019-07-10,,nonaktif',
    ]));
    expect($batch->valid_rows)->toBe(3);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();

    $budi = Member::query()->where('name', 'Budi Santoso')->with('workUnit', 'user')->sole();
    expect($budi->member_number)->toBe('SPR-0051')
        ->and($budi->phone)->toBe('081234567890')
        ->and($budi->joined_at->toDateString())->toBe('2020-01-15')
        ->and($budi->salary_deduction_amount)->toBe(300000)
        ->and($budi->workUnit->name)->toBe('Laboratorium')
        ->and($budi->user->password)->toBeNull()
        ->and($budi->user->hasRole('anggota'))->toBeTrue();

    expect(Member::query()->where('member_number', 'SPR-0050')->sole()->name)->toBe('Dewi Lestari');
    $siti = Member::query()->where('member_number', 'SPR-0007')->with('user')->sole();
    expect($siti->status->value)->toBe('inactive')
        ->and($siti->user->is_active)->toBeFalse();

    $this->postJson('/api/v1/members', [
        'name' => 'Anggota Baru', 'work_unit_id' => $budi->work_unit_id, 'joined_at' => '2025-01-01', 'salary_deduction_amount' => 0,
    ])->assertJsonPath('data.member_number', 'SPR-0052');
});

it('akun hasil impor belum bisa login sampai admin reset password', function () {
    $batch = uploadMembers(MEMBER_HEADER.'SPR-0010,Dewi Lestari,Farmasi,,2021-02-01,0,');
    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();
    $member = Member::query()->where('member_number', 'SPR-0010')->sole();

    $this->getJson("/api/v1/members/{$member->id}")->assertJsonPath('data.account.has_password', false);
    $password = $this->postJson("/api/v1/members/{$member->id}/reset-password")->json('data.temporary_password');
    auth()->guard('web')->logout();

    $this->withHeader('Referer', 'http://localhost');
    $this->postJson('/api/v1/auth/login', ['username' => 'SPR-0010', 'password' => ''])->assertUnprocessable();
    $this->postJson('/api/v1/auth/login', ['username' => 'SPR-0010', 'password' => 'apa-saja'])->assertStatus(401);
    $this->postJson('/api/v1/auth/login', ['username' => 'SPR-0010', 'password' => $password])
        ->assertOk()
        ->assertJsonPath('data.must_change_password', true);
});

it('mendeteksi setiap jenis baris anggota bermasalah', function () {
    Member::factory()->create(['member_number' => 'SPR-0001']);
    WorkUnit::factory()->create(['name' => 'Gudang Lama', 'is_active' => false]);

    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        'SPR-0002,Dewi Lestari,Farmasi,,2021-02-01,0,',
        'SPR-0002,Dewi Ganda,Farmasi,,2021-02-01,0,',
        'SPR-0001,Sudah Ada,Farmasi,,2021-02-01,0,',
        'ABC-1,Format Salah,Farmasi,,2021-02-01,0,',
        ',Budi 2,Farmasi,,2021-02-01,0,',
        ',Budi Santoso,Farmasi,0812,2021-02-01,0,',
        ',Budi Santoso,Farmasi,,31-31-2021,0,',
        ',Budi Santoso,Farmasi,,2021-02-01,250500,',
        ',Budi Santoso,Farmasi,,2021-02-01,0,keluar',
        ',Budi Santoso,Gudang Lama,,2021-02-01,0,',
    ]));

    $errors = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['row_number'] => implode(' | ', $row['errors'])]);

    expect($batch->valid_rows)->toBe(0)
        ->and($errors[2])->toContain('SPR-0002 muncul lebih dari sekali')
        ->and($errors[4])->toContain('SPR-0001 sudah terdaftar')
        ->and($errors[5])->toContain('Nomor anggota harus berformat SPR-0001')
        ->and($errors[6])->toContain('Nama hanya boleh berisi huruf')
        ->and($errors[7])->toContain('Nomor HP harus diawali 08')
        ->and($errors[8])->toContain('Tanggal bergabung harus berformat Y-m-d')
        ->and($errors[9])->toContain('Potong gaji harus kelipatan 1000')
        ->and($errors[10])->toContain('Status harus salah satu dari: aktif, nonaktif')
        ->and($errors[11])->toContain('Unit kerja Gudang Lama nonaktif');
});

it('menilai tanggal_bergabung dengan hari WIB, bukan UTC (AR-17)', function () {
    // 18 Des 02.00 WIB = 17 Des 19.00 UTC.
    $this->travelTo('2026-12-17 19:00:00');
    $batch = uploadMembers(MEMBER_HEADER.implode("\n", [
        ',Hari Ini,Farmasi,,2026-12-18,,',
        ',Besok Saja,Farmasi,,2026-12-19,,',
    ]));

    $rows = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->json('data'))->values();

    expect($rows[0]['errors'])->toBe([])
        ->and(implode(' | ', $rows[1]['errors']))->toContain('Tanggal bergabung tidak boleh melewati 2026-12-18');
});
