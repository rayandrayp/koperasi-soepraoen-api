<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\WalletPayToken;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->member = memberWithBalance(50000);
    $this->actingAs($this->member->user);
});

it('menampilkan saldo dan mutasi milik anggota sendiri', function () {
    $this->getJson('/api/v1/me/wallet')
        ->assertOk()
        ->assertJsonPath('data.balance', 50000)
        ->assertJsonPath('data.member.member_number', $this->member->member_number)
        ->assertJsonPath('data.pin.is_set', true);

    $this->getJson('/api/v1/me/wallet/transactions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'adjustment')
        ->assertJsonPath('data.0.amount', 50000)
        ->assertJsonPath('data.0.balance_after', 50000);
});

it('membuat dan mengganti PIN dengan PIN lama', function () {
    $baru = memberWithBalance(0, null);
    $this->actingAs($baru->user);

    $this->putJson('/api/v1/me/wallet/pin', ['pin' => '123456', 'pin_confirmation' => '123456'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pin']);
    $this->putJson('/api/v1/me/wallet/pin', ['pin' => '111111', 'pin_confirmation' => '111111'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pin']);
    $this->putJson('/api/v1/me/wallet/pin', ['pin' => '27182', 'pin_confirmation' => '27182'])
        ->assertUnprocessable()->assertJsonValidationErrors(['pin']);

    $this->putJson('/api/v1/me/wallet/pin', ['pin' => '271828', 'pin_confirmation' => '271828'])
        ->assertOk()->assertJsonPath('data.pin.is_set', true);

    $this->putJson('/api/v1/me/wallet/pin', ['pin' => '314159', 'pin_confirmation' => '314159'])
        ->assertUnprocessable()->assertJsonPath('code', 'PIN_INVALID');
    $this->putJson('/api/v1/me/wallet/pin', ['current_pin' => '271828', 'pin' => '314159', 'pin_confirmation' => '314159'])
        ->assertOk();
});

it('menerbitkan kode bayar 12 digit dengan PIN dan membatalkan kode lama', function () {
    $first = $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'active')
        ->json('data');

    expect($first['code'])->toMatch('/^\d{12}$/');

    $second = $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data');

    $this->getJson("/api/v1/me/pay-tokens/{$first['id']}")
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.code', null);
    $this->getJson("/api/v1/me/pay-tokens/{$second['id']}")->assertJsonPath('data.code', $second['code']);

    $this->travel(61)->seconds();
    $this->getJson("/api/v1/me/pay-tokens/{$second['id']}")
        ->assertJsonPath('data.status', 'expired')
        ->assertJsonPath('data.code', null);
});

it('mengunci PIN setelah 5 kali salah', function () {
    foreach (range(1, 4) as $i) {
        $this->postJson('/api/v1/me/pay-tokens', ['pin' => '000001'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PIN_INVALID')
            ->assertJsonPath('message', 'PIN salah. Sisa '.(5 - $i).' kali percobaan sebelum terkunci.');
    }

    $this->postJson('/api/v1/me/pay-tokens', ['pin' => '000001'])->assertStatus(423)->assertJsonPath('code', 'PIN_LOCKED');
    // PIN benar pun ditolak selama terkunci.
    $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertStatus(423)->assertJsonPath('code', 'PIN_LOCKED');

    expect(WalletPayToken::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('action', 'wallet.pin_locked')->count())->toBe(1);

    $this->travel(16)->minutes();
    $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated();
});

it('menolak kode bayar tanpa PIN, tanpa saldo, atau untuk anggota nonaktif', function () {
    $tanpaPin = memberWithBalance(1000, null);
    $this->actingAs($tanpaPin->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])
        ->assertUnprocessable()->assertJsonPath('code', 'PIN_NOT_SET');

    $kosong = memberWithBalance(0);
    $this->actingAs($kosong->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])
        ->assertUnprocessable()->assertJsonPath('code', 'WALLET_EMPTY');

    $nonaktif = memberWithBalance(1000, '135790');
    $nonaktif->update(['status' => 'inactive']);
    $this->actingAs($nonaktif->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])
        ->assertForbidden()->assertJsonPath('code', 'MEMBER_INACTIVE');
});

it('anggota tidak bisa melihat kode bayar anggota lain dan peran lain tidak punya saldo', function () {
    $lain = memberWithBalance(1000);
    $token = $this->actingAs($lain->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->json('data');

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pay-tokens/{$token['id']}")->assertNotFound();

    $this->actingAs(userWithRole(Role::Kasir))->getJson('/api/v1/me/wallet')->assertForbidden();
    $this->actingAs(userWithRole(Role::Admin))->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertForbidden();
});
