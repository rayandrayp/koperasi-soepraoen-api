<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Member;
use App\Services\AuditLogger;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus', 'name' => 'Pengurus']);
    $this->member = Member::factory()->create();

    $this->actingAs($this->admin);

    // 10 Des 23.30 WIB (16.30 UTC) dan 11 Des 09.00 WIB.
    $this->travelTo('2026-12-10 16:30:00');
    app(AuditLogger::class)->record('member.status_changed', $this->member, ['status' => 'active'], ['status' => 'inactive']);

    $this->travelTo('2026-12-11 02:00:00');
    app(AuditLogger::class)->record('wallet.adjusted', $this->member->wallet, ['balance' => 0], ['balance' => 5000]);
    app(AuditLogger::class)->record('wallet.pin_reset', $this->member->wallet);

    // Proses sistem: tanpa pengguna.
    AuditLog::create(['action' => 'order.late_payment', 'created_at' => now()->addMinute()]);

    $this->travelTo('2026-12-11 05:00:00');
});

it('menampilkan audit log terbaru di atas dengan pelaku dan jenis objek pendek', function () {
    $this->getJson('/api/v1/audit-logs')
        ->assertOk()
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('data.0.action', 'order.late_payment')
        ->assertJsonPath('data.0.user', null)
        ->assertJsonPath('data.0.auditable', null)
        ->assertJsonPath('data.2.action', 'wallet.adjusted')
        ->assertJsonPath('data.2.user', ['id' => $this->admin->id, 'name' => 'Pengurus', 'username' => 'pengurus'])
        ->assertJsonPath('data.2.auditable', ['type' => 'wallet', 'id' => $this->member->wallet->id])
        ->assertJsonPath('data.2.old_values', ['balance' => 0])
        ->assertJsonPath('data.2.new_values', ['balance' => 5000])
        ->assertJsonPath('data.3.auditable', ['type' => 'member', 'id' => $this->member->id]);
});

it('memfilter aksi persis, awalan, pengguna, objek, dan tanggal WIB', function () {
    $this->getJson('/api/v1/audit-logs?action=wallet.adjusted')->assertJsonPath('meta.total', 1);
    $this->getJson('/api/v1/audit-logs?action=wallet.')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/audit-logs?action=wallet')->assertJsonPath('meta.total', 0);
    $this->getJson("/api/v1/audit-logs?user_id={$this->admin->id}")->assertJsonPath('meta.total', 3);
    $this->getJson("/api/v1/audit-logs?auditable_type=member&auditable_id={$this->member->id}")
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.action', 'member.status_changed');
    $this->getJson('/api/v1/audit-logs?from=2026-12-10&to=2026-12-10')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.action', 'member.status_changed');
    $this->getJson('/api/v1/audit-logs?auditable_type=member')->assertJsonValidationErrors('auditable_id');
});

it('mendaftar jenis aksi untuk pilihan filter', function () {
    $this->getJson('/api/v1/audit-logs/actions')
        ->assertOk()
        ->assertExactJson(['data' => ['member.status_changed', 'order.late_payment', 'wallet.adjusted', 'wallet.pin_reset']]);
});

it('mengekspor audit log sebagai CSV', function () {
    $rows = csvRows($this->get('/api/v1/audit-logs?format=csv&action=wallet.adjusted')->assertOk());

    expect($rows)->toBe([
        ['waktu', 'aksi', 'pengguna', 'objek', 'objek_id', 'nilai_lama', 'nilai_baru', 'ip'],
        ['2026-12-11 09:00:00', 'wallet.adjusted', 'pengurus', 'wallet', (string) $this->member->wallet->id, '{"balance":0}', '{"balance":5000}', '127.0.0.1'],
    ]);
});

it('tidak mencatat pembukaan audit log', function () {
    $this->getJson('/api/v1/audit-logs')->assertOk();

    expect(AuditLog::count())->toBe(4);
});

it('hanya untuk admin', function () {
    $this->actingAs(userWithRole(Role::Kasir))->getJson('/api/v1/audit-logs')->assertForbidden();
    $this->actingAs(userWithRole(Role::Kasir))->getJson('/api/v1/audit-logs/actions')->assertForbidden();
    $this->actingAs($this->member->user)->getJson('/api/v1/audit-logs')->assertForbidden();
});
