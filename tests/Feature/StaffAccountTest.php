<?php

use App\Enums\ErrorCode;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus', 'name' => 'Pengurus']);
    $this->kasir = userWithRole(Role::Kasir, ['username' => 'kasir.satu', 'name' => 'Kasir Satu']);
    $this->actingAs($this->admin);
});

it('membuat akun kasir dengan password sementara yang wajib diganti', function () {
    $response = $this->postJson('/api/v1/users', ['username' => 'kasir.dua', 'name' => 'Kasir Dua', 'role' => 'kasir'])
        ->assertCreated()
        ->assertJsonPath('data.username', 'kasir.dua')
        ->assertJsonPath('data.roles', ['kasir'])
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.must_change_password', true);

    $user = User::where('username', 'kasir.dua')->firstOrFail();

    expect(Hash::check($response->json('meta.temporary_password'), (string) $user->password))->toBeTrue()
        ->and(AuditLog::where('action', 'user.created')->firstOrFail()->new_values)->toEqual(['username' => 'kasir.dua', 'name' => 'Kasir Dua', 'role' => 'kasir']);
});

it('memvalidasi username unik dan tidak seluruhnya angka (dicadangkan untuk NRP)', function () {
    $this->postJson('/api/v1/users', ['username' => 'kasir.satu', 'name' => 'X', 'role' => 'kasir'])->assertJsonValidationErrors('username');
    $this->postJson('/api/v1/users', ['username' => '11960012340001', 'name' => 'X', 'role' => 'kasir'])->assertJsonValidationErrors('username');
    $this->postJson('/api/v1/users', ['username' => 'kasir dua', 'name' => 'X', 'role' => 'kasir'])->assertJsonValidationErrors('username');
    $this->postJson('/api/v1/users', ['username' => 'anggota1', 'name' => 'X', 'role' => 'anggota'])->assertJsonValidationErrors('role');
});

it('hanya mendaftar akun staf, bisa difilter peran dan status', function () {
    Member::factory()->create();
    userWithRole(Role::Kasir, ['username' => 'kasir.lama', 'is_active' => false]);

    $this->getJson('/api/v1/users')->assertOk()->assertJsonPath('meta.total', 3);
    $this->getJson('/api/v1/users?role=kasir')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/users?role=kasir&is_active=1')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.username', 'kasir.satu');
    $this->getJson('/api/v1/users?q=kasir.s')->assertJsonPath('meta.total', 1);
});

it('menyembunyikan akun anggota dari endpoint staf', function () {
    $member = Member::factory()->create();

    $this->getJson("/api/v1/users/{$member->user_id}")->assertNotFound();
    $this->postJson("/api/v1/users/{$member->user_id}/deactivate")->assertNotFound();
});

it('mengubah nama dan peran, dicatat di audit', function () {
    $this->putJson("/api/v1/users/{$this->kasir->id}", ['name' => 'Kasir Utama', 'role' => 'admin'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Kasir Utama')
        ->assertJsonPath('data.roles', ['admin']);

    expect(AuditLog::where('action', 'user.role_changed')->firstOrFail())
        ->old_values->toBe(['role' => 'kasir'])
        ->new_values->toBe(['role' => 'admin']);
});

it('menolak admin mengubah peran atau menonaktifkan dirinya sendiri', function () {
    userWithRole(Role::Admin);

    $this->putJson("/api/v1/users/{$this->admin->id}", ['name' => 'Pengurus Baru', 'role' => 'kasir'])->assertJsonValidationErrors('role');
    $this->putJson("/api/v1/users/{$this->admin->id}", ['name' => 'Pengurus Baru', 'role' => 'admin'])->assertOk();
    $this->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');
    $this->postJson("/api/v1/users/{$this->admin->id}/reset-password")->assertUnprocessable();
});

it('boleh menonaktifkan dan menurunkan admin lain selama masih ada admin aktif', function () {
    $other = userWithRole(Role::Admin, ['username' => 'admin.dua']);

    $this->postJson("/api/v1/users/{$other->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    // Admin nonaktif boleh diturunkan: tidak mengurangi jumlah admin aktif.
    $this->putJson("/api/v1/users/{$other->id}", ['name' => 'Admin Dua', 'role' => 'kasir'])->assertOk()->assertJsonPath('data.roles', ['kasir']);
});

it('menolak menonaktifkan atau menurunkan admin aktif terakhir', function () {
    // Lewat HTTP pelakunya selalu admin aktif lain, jadi kondisi ini hanya muncul saat balapan
    // (lihat test konkurensi); di sini diuji langsung pada layanan.
    $service = app(UserService::class);

    $lastAdmin = fn (Closure $action) => expect($action)->toThrow(
        fn (BusinessException $e) => expect($e->errorCode)->toBe(ErrorCode::LastAdminRequired),
    );

    $lastAdmin(fn () => $service->setActive($this->admin, false, $this->kasir));
    $lastAdmin(fn () => $service->update($this->admin, 'Pengurus', Role::Kasir, $this->kasir));

    expect($this->admin->refresh()->is_active)->toBeTrue()
        ->and($this->admin->hasRole('admin'))->toBeTrue();
});

it('menolak menonaktifkan akun yang masih punya shift terbuka', function () {
    openShiftFor($this->kasir);

    $this->postJson("/api/v1/users/{$this->kasir->id}/deactivate")
        ->assertConflict()
        ->assertJsonPath('code', 'USER_HAS_OPEN_SHIFT');

    expect($this->kasir->refresh()->is_active)->toBeTrue();
});

it('menonaktifkan akun: login ditolak dan sesi diakhiri', function () {
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert(['id' => 'sesi-kasir', 'user_id' => $this->kasir->id, 'payload' => '', 'last_activity' => now()->timestamp]);

    $this->postJson("/api/v1/users/{$this->kasir->id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);

    expect(DB::table('sessions')->where('user_id', $this->kasir->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'user.status_changed')->firstOrFail()->new_values)->toBe(['is_active' => false]);

    $this->postJson("/api/v1/users/{$this->kasir->id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
});

it('mereset password staf dan mewajibkan ganti password', function () {
    $password = $this->postJson("/api/v1/users/{$this->kasir->id}/reset-password")
        ->assertOk()
        ->assertJsonPath('data.username', 'kasir.satu')
        ->json('data.temporary_password');

    $this->kasir->refresh();

    expect(Hash::check($password, (string) $this->kasir->password))->toBeTrue()
        ->and($this->kasir->must_change_password)->toBeTrue()
        ->and(AuditLog::where('action', 'user.password_reset')->exists())->toBeTrue();
});

it('hanya untuk admin', function () {
    $this->actingAs($this->kasir)->getJson('/api/v1/users')->assertForbidden();
    $this->actingAs($this->kasir)->postJson('/api/v1/users', ['username' => 'x.y', 'name' => 'X', 'role' => 'admin'])->assertForbidden();
    $this->actingAs($this->kasir)->postJson("/api/v1/users/{$this->admin->id}/deactivate")->assertForbidden();
    $this->actingAs(Member::factory()->create()->user)->getJson('/api/v1/users')->assertForbidden();
});
