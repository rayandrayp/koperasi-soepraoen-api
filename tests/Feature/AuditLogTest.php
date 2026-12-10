<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Services\AuditLogger;

it('mencatat pelaku, objek, dan nilai lama/baru', function () {
    $admin = userWithRole(Role::Admin);
    $subjek = userWithRole(Role::Kasir);
    $this->actingAs($admin);

    $log = app(AuditLogger::class)->record('user.role_changed', $subjek, ['roles' => ['kasir']], ['roles' => ['admin']]);

    expect($log->fresh())
        ->user_id->toBe($admin->id)
        ->action->toBe('user.role_changed')
        ->auditable_type->toBe($subjek->getMorphClass())
        ->auditable_id->toBe($subjek->id)
        ->old_values->toBe(['roles' => ['kasir']])
        ->new_values->toBe(['roles' => ['admin']])
        ->ip_address->toBe('127.0.0.1');
});

it('tidak dapat diubah', function () {
    $log = app(AuditLogger::class)->record('uji');

    $log->update(['action' => 'diubah']);
})->throws(LogicException::class, 'Audit log tidak boleh diubah.');

it('tidak dapat dihapus', function () {
    $log = app(AuditLogger::class)->record('uji');

    $log->delete();
})->throws(LogicException::class, 'Audit log tidak boleh dihapus.');

it('tetap mencatat tanpa pelaku untuk proses sistem', function () {
    expect(app(AuditLogger::class)->record('sistem.uji')->user_id)->toBeNull();
    expect(AuditLog::count())->toBe(1);
});
