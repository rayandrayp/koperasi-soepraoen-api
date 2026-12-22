<?php

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\WorkUnit;
use Database\Seeders\UsipaReferenceSeeder;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin);
    $this->actingAs($this->admin);
});

it('admin mengelola master pangkat dengan urutan dan nominal potongan', function () {
    $this->postJson('/api/v1/ranks', ['name' => 'Serka', 'sort_order' => 9, 'deduction_amount' => 50000])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Serka')
        ->assertJsonPath('data.sort_order', 9)
        ->assertJsonPath('data.deduction_amount', 50000)
        ->assertJsonPath('data.is_active', true);
    $this->postJson('/api/v1/ranks', ['name' => 'Prada', 'sort_order' => 1])->assertCreated()->assertJsonPath('data.deduction_amount', null);

    $this->getJson('/api/v1/ranks')->assertOk()
        ->assertJsonPath('data.0.name', 'Prada')
        ->assertJsonPath('data.1.name', 'Serka');

    $serka = Rank::query()->where('name', 'Serka')->sole();
    $this->patchJson("/api/v1/ranks/{$serka->id}", ['deduction_amount' => null, 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.deduction_amount', null)
        ->assertJsonPath('data.is_active', false);

    $this->postJson('/api/v1/ranks', ['name' => 'Prada'])->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/ranks', ['name' => 'Pratu', 'deduction_amount' => -1])->assertJsonValidationErrors('deduction_amount');
});

it('admin mengelola master satker', function () {
    $id = $this->postJson('/api/v1/satkers', ['name' => 'Rumkit Tk II'])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/satkers/{$id}", ['name' => 'Rumkit Tk II Soepraoen'])->assertOk()->assertJsonPath('data.name', 'Rumkit Tk II Soepraoen');
    $this->getJson('/api/v1/satkers?q=soepraoen')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson('/api/v1/satkers', ['name' => 'Rumkit Tk II Soepraoen'])->assertJsonValidationErrors('name');
});

it('kasir dan anggota tidak dapat mengubah master pangkat dan satker', function () {
    $rank = Rank::factory()->create();

    $this->actingAs(userWithRole(Role::Kasir));
    $this->postJson('/api/v1/ranks', ['name' => 'Kopda'])->assertForbidden();
    $this->patchJson("/api/v1/ranks/{$rank->id}", ['name' => 'Kopda'])->assertForbidden();
    $this->postJson('/api/v1/satkers', ['name' => 'Kodim'])->assertForbidden();

    $this->actingAs(Member::factory()->create()->user);
    $this->postJson('/api/v1/ranks', ['name' => 'Kopda'])->assertForbidden();
});

it('menyimpan pangkat, satker, dan ID Pelanggan USIPA anggota', function () {
    $rank = Rank::factory()->create(['name' => 'Serka']);
    $satker = Satker::factory()->create(['name' => 'Rumkit Tk II']);

    $this->postJson('/api/v1/members', [
        'member_number' => '21050',
        'usipa_customer_id' => 'PLG-0021',
        'name' => 'Budi Santoso',
        'rank_id' => $rank->id,
        'work_unit_id' => WorkUnit::factory()->create()->id,
        'satker_id' => $satker->id,
        'joined_at' => '2024-01-01',
        'salary_deduction_amount' => 0,
    ])->assertCreated()
        ->assertJsonPath('data.usipa_customer_id', 'PLG-0021')
        ->assertJsonPath('data.rank.name', 'Serka')
        ->assertJsonPath('data.satker.name', 'Rumkit Tk II');

    $member = Member::query()->where('member_number', '21050')->sole();
    $this->patchJson("/api/v1/members/{$member->id}", ['rank_id' => null, 'satker_id' => null])
        ->assertOk()
        ->assertJsonPath('data.rank', null)
        ->assertJsonPath('data.satker', null);
});

it('menolak NRP, ID USIPA ganda serta pangkat dan satker nonaktif', function () {
    $existing = Member::factory()->create(['usipa_customer_id' => 'PLG-1']);
    $payload = [
        'name' => 'Budi Santoso',
        'work_unit_id' => WorkUnit::factory()->create()->id,
        'joined_at' => '2024-01-01',
        'salary_deduction_amount' => 0,
    ];

    $this->postJson('/api/v1/members', [...$payload, 'member_number' => $existing->member_number])->assertJsonValidationErrors('member_number');
    $this->postJson('/api/v1/members', [...$payload, 'member_number' => '9', 'usipa_customer_id' => 'PLG-1'])->assertJsonValidationErrors('usipa_customer_id');
    $this->postJson('/api/v1/members', [...$payload, 'member_number' => '9', 'rank_id' => Rank::factory()->create(['is_active' => false])->id])->assertJsonValidationErrors('rank_id');
    $this->postJson('/api/v1/members', [...$payload, 'member_number' => '9', 'satker_id' => Satker::factory()->create(['is_active' => false])->id])->assertJsonValidationErrors('satker_id');
});

it('mengubah NRP ikut mengganti username login dan tercatat di audit', function () {
    $member = Member::factory()->create(['member_number' => '1111']);
    $member->user->update(['username' => '1111']);
    $other = Member::factory()->create();

    $this->patchJson("/api/v1/members/{$member->id}", ['member_number' => $other->member_number])->assertJsonValidationErrors('member_number');
    $this->patchJson("/api/v1/members/{$member->id}", ['member_number' => '1111'])->assertOk();
    expect(AuditLog::query()->where('action', 'member.number_changed')->count())->toBe(0);

    $this->patchJson("/api/v1/members/{$member->id}", ['member_number' => '2222'])
        ->assertOk()
        ->assertJsonPath('data.member_number', '2222');

    expect($member->user->fresh()?->username)->toBe('2222');
    $log = AuditLog::query()->where('action', 'member.number_changed')->sole();
    expect($log->old_values)->toBe(['member_number' => '1111'])
        ->and($log->new_values)->toBe(['member_number' => '2222']);
});

it('mengubah status keanggotaan tanpa mengubah akun, kecuali meninggal dunia', function () {
    $member = Member::factory()->create();

    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'retired', 'reason' => 'Pensiun TMT 1 Januari 2027'])
        ->assertOk()
        ->assertJsonPath('data.membership_status', 'retired')
        ->assertJsonPath('data.status', 'active');

    $log = AuditLog::query()->where('action', 'member.membership_status_changed')->sole();
    expect($log->old_values)->toBe(['membership_status' => 'active'])
        ->and($log->new_values)->toEqual(['membership_status' => 'retired', 'reason' => 'Pensiun TMT 1 Januari 2027'])
        ->and($log->user_id)->toBe($this->admin->id);

    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'deceased', 'reason' => 'Meninggal dunia'])
        ->assertOk()
        ->assertJsonPath('data.membership_status', 'deceased')
        ->assertJsonPath('data.status', 'inactive');

    expect($member->fresh()?->status)->toBe(MemberStatus::Inactive)
        ->and($member->user->fresh()?->is_active)->toBeFalse()
        ->and(AuditLog::query()->where('action', 'member.status_changed')->count())->toBe(1);

    $this->postJson("/api/v1/members/{$member->id}/activate")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'MEMBER_DECEASED');

    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'active', 'reason' => 'Salah input'])
        ->assertOk()
        ->assertJsonPath('data.status', 'inactive');
    $this->postJson("/api/v1/members/{$member->id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
});

it('memvalidasi perubahan status keanggotaan dan membatasinya untuk admin', function () {
    $member = Member::factory()->create();

    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'keluar', 'reason' => 'x'])
        ->assertJsonValidationErrors(['membership_status', 'reason']);

    $this->actingAs($member->user);
    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'retired', 'reason' => 'Pensiun'])->assertForbidden();

    $this->actingAs(userWithRole(Role::Kasir));
    $this->postJson("/api/v1/members/{$member->id}/membership-status", ['membership_status' => 'retired', 'reason' => 'Pensiun'])->assertForbidden();
});

it('menyaring anggota menurut pangkat, satker, dan status keanggotaan', function () {
    $rank = Rank::factory()->create();
    $satker = Satker::factory()->create();
    Member::factory()->create(['name' => 'Budi Santoso', 'rank_id' => $rank->id]);
    Member::factory()->create(['name' => 'Dewi Lestari', 'satker_id' => $satker->id]);
    Member::factory()->create(['name' => 'Siti Aminah', 'membership_status' => MembershipStatus::Mutation]);

    $this->getJson("/api/v1/members?rank_id={$rank->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Budi Santoso');
    $this->getJson("/api/v1/members?satker_id={$satker->id}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Dewi Lestari');
    $this->getJson('/api/v1/members?membership_status=mutation')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Siti Aminah');
    $this->getJson('/api/v1/members?membership_status=keluar')->assertUnprocessable();
});

it('seeder referensi USIPA mengisi pangkat berurutan tanpa menimpa suntingan', function () {
    $this->seed(UsipaReferenceSeeder::class);

    expect(Rank::query()->count())->toBe(27)
        ->and(Rank::query()->orderBy('sort_order')->pluck('name')->all())->toBe(UsipaReferenceSeeder::RANKS)
        ->and(Rank::query()->whereNotNull('deduction_amount')->exists())->toBeFalse()
        ->and(Satker::query()->pluck('name')->all())->toBe(['RS Tk.II dr. Soepraoen']);

    Rank::query()->where('name', 'SERKA')->update(['deduction_amount' => 50000, 'is_active' => false]);
    $this->seed(UsipaReferenceSeeder::class);

    expect(Rank::query()->count())->toBe(27)
        ->and(Rank::query()->where('name', 'SERKA')->sole())
        ->deduction_amount->toBe(50000)
        ->is_active->toBeFalse();
});
