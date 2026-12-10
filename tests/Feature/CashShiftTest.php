<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CashShift;
use Illuminate\Database\UniqueConstraintViolationException;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin);
    $this->kasir = userWithRole(Role::Kasir);
    $this->kasirLain = userWithRole(Role::Kasir);
    $this->actingAs($this->kasir);
});

it('membuka shift dan menolak shift kedua yang masih terbuka', function () {
    $this->postJson('/api/v1/shifts', ['opening_cash' => 150000])
        ->assertCreated()
        ->assertJsonPath('data.opening_cash', 150000)
        ->assertJsonPath('data.cashier.id', $this->kasir->id);

    $this->postJson('/api/v1/shifts', ['opening_cash' => 0])
        ->assertConflict()
        ->assertJsonPath('code', 'SHIFT_ALREADY_OPEN');

    $this->postJson('/api/v1/shifts', ['opening_cash' => -1])->assertJsonValidationErrors(['opening_cash']);

    // Kasir lain tetap boleh membuka shift sendiri.
    $this->actingAs($this->kasirLain)->postJson('/api/v1/shifts', ['opening_cash' => 0])->assertCreated();
});

it('database menolak dua shift terbuka untuk pengguna yang sama', function () {
    openShiftFor($this->kasir);

    expect(fn () => CashShift::create(['user_id' => $this->kasir->id, 'status' => 'open', 'opened_at' => now(), 'opening_cash' => 0]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('membuka shift baru setelah shift lama ditutup', function () {
    $shift = openShiftFor($this->kasir, 10000);

    $this->postJson("/api/v1/shifts/{$shift->id}/close", ['counted_cash' => 10000])
        ->assertOk()
        ->assertJsonPath('data.cash_difference', 0);

    $this->postJson("/api/v1/shifts/{$shift->id}/close", ['counted_cash' => 10000])
        ->assertConflict()
        ->assertJsonPath('code', 'SHIFT_CLOSED');

    $this->postJson('/api/v1/shifts', ['opening_cash' => 20000])->assertCreated();
});

it('kasir hanya melihat dan menutup shift miliknya', function () {
    $milikLain = openShiftFor($this->kasirLain);
    openShiftFor($this->kasir);

    $this->getJson("/api/v1/shifts/{$milikLain->id}")->assertForbidden();
    $this->postJson("/api/v1/shifts/{$milikLain->id}/close", ['counted_cash' => 0])->assertForbidden();
    $this->getJson("/api/v1/shifts?user_id={$this->kasirLain->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cashier.id', $this->kasir->id);
});

it('admin melihat semua shift dan dapat menutup shift yang ditinggal kasir', function () {
    $shift = openShiftFor($this->kasir, 75000);
    openShiftFor($this->kasirLain);

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/shifts')->assertJsonCount(2, 'data');
    $this->getJson("/api/v1/shifts?user_id={$this->kasir->id}&status=open")->assertJsonCount(1, 'data');

    $this->postJson("/api/v1/shifts/{$shift->id}/close", ['counted_cash' => 70000, 'note' => 'Ditutup admin'])
        ->assertOk()
        ->assertJsonPath('data.closed_by.id', $this->admin->id)
        ->assertJsonPath('data.cash_difference', -5000);

    $log = AuditLog::query()->where('action', 'shift.closed')->sole();
    expect($log->user_id)->toBe($this->admin->id)
        ->and($log->new_values)->toMatchArray(['closed_by_other' => true, 'expected_cash' => 75000, 'counted_cash' => 70000]);
});
