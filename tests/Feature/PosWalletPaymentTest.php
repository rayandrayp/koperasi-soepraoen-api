<?php

use App\Enums\Role;
use App\Models\PosBill;
use App\Models\Sale;
use App\Models\WalletPayToken;
use App\Models\WalletTransaction;
use App\Services\CashShiftService;
use App\Services\WalletService;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    $this->shift = openShiftFor($this->kasir, 100000);
    $this->member = memberWithBalance(50000);
    $this->gula = productWithStock(20, ['selling_price' => 16000]);
});

/**
 * Anggota menerbitkan kode bayar; mengembalikan kodenya.
 */
function issueCode(object $member): string
{
    return test()->actingAs($member->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');
}

function claimCode(object $kasir, string $code, int $amountDue): TestResponse
{
    return test()->actingAs($kasir)->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => $amountDue]);
}

it('membayar dengan kode bayar + tunai: saldo dipotong atomik, struk memuat sisa saldo', function () {
    $code = issueCode($this->member);

    $claim = claimCode($this->kasir, $code, 64000)
        ->assertOk()
        ->assertJsonPath('data.status', 'claimed')
        ->assertJsonPath('data.member.member_number', $this->member->member_number)
        ->assertJsonPath('data.wallet_amount', 50000)
        ->json('data');

    $tokenId = $claim['id'];
    $this->actingAs($this->member->user)->getJson("/api/v1/me/pay-tokens/{$tokenId}")->assertJsonPath('data.status', 'claimed');
    expect($this->member->wallet->fresh()?->balance)->toBe(50000);

    $this->actingAs($this->kasir);
    $sale = postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 4]],
        'payments' => [
            ['method' => 'wallet', 'amount' => 50000, 'pay_token_id' => $tokenId],
            ['method' => 'cash', 'amount' => 14000, 'cash_received' => 20000],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.member.id', $this->member->id)
        ->assertJsonPath('data.payments.0.method', 'wallet')
        ->assertJsonPath('data.payments.0.pay_token_id', $tokenId)
        ->assertJsonPath('data.payments.1.change_amount', 6000)
        ->json('data');

    expect($this->member->wallet->fresh()?->balance)->toBe(0)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(16)
        ->and(WalletTransaction::query()->where('type', 'purchase')->sole()->amount)->toBe(-50000);

    $this->getJson("/api/v1/sales/{$sale['id']}/receipt")
        ->assertJsonPath('data.member.name', $this->member->name)
        ->assertJsonPath('data.wallet_balance_after', 0)
        ->assertJsonPath('data.change_amount', 6000);

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pay-tokens/{$tokenId}")
        ->assertJsonPath('data.status', 'used')
        ->assertJsonPath('data.used.sale_number', $sale['number'])
        ->assertJsonPath('data.used.sale_total', 64000)
        ->assertJsonPath('data.used.wallet_amount', 50000)
        ->assertJsonPath('data.used.balance_after', 0);

    // Kode yang sudah dipakai tidak bisa ditebus lagi.
    claimCode($this->kasir, $code, 1000)->assertConflict()->assertJsonPath('code', 'PAY_CODE_USED');

    $summary = app(CashShiftService::class)->summarize($this->shift);
    expect($summary['payments'])->toBe(['cash' => 14000, 'wallet' => 50000, 'qris' => 0, 'credit' => 0])
        ->and($summary['expected_cash'])->toBe(114000);

    $this->artisan('wallet:check')->assertSuccessful();
});

it('menolak kode yang tidak dikenal, kedaluwarsa, atau sudah ditebus kasir lain', function () {
    claimCode($this->kasir, '000000000000', 1000)->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_INVALID');

    $code = issueCode($this->member);
    $this->travel(61)->seconds();
    claimCode($this->kasir, $code, 1000)->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_EXPIRED');

    $code = issueCode($this->member);
    claimCode($this->kasir, $code, 1000)->assertOk()->assertJsonPath('data.wallet_amount', 1000);

    $kasirLain = userWithRole(Role::Kasir);
    openShiftFor($kasirLain);
    claimCode($kasirLain, $code, 1000)->assertConflict()->assertJsonPath('code', 'PAY_CODE_USED');

    // Kasir lain juga tidak bisa memakai tebusan milik kasir pertama.
    $token = WalletPayToken::query()->where('code', $code)->sole();
    $this->actingAs($kasirLain);
    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
        'payments' => [['method' => 'wallet', 'amount' => 1000, 'pay_token_id' => $token->id], ['method' => 'cash', 'amount' => 15000, 'cash_received' => 15000]],
    ])->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_INVALID');
});

it('membatalkan tebusan tanpa memotong saldo dan menolak tebusan yang lewat waktu', function () {
    $code = issueCode($this->member);
    $tokenId = claimCode($this->kasir, $code, 16000)->json('data.id');

    $this->postJson("/api/v1/pay-tokens/{$tokenId}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->actingAs($this->member->user)->getJson("/api/v1/me/pay-tokens/{$tokenId}")->assertJsonPath('data.status', 'cancelled');

    $this->actingAs($this->kasir);
    $payload = fn (int $id) => [
        'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
        'payments' => [['method' => 'wallet', 'amount' => 16000, 'pay_token_id' => $id]],
    ];
    postSale($payload($tokenId))->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_EXPIRED');

    $code = issueCode($this->member);
    $tokenId = claimCode($this->kasir, $code, 16000)->json('data.id');
    $this->travel(301)->seconds();
    $this->actingAs($this->kasir);
    postSale($payload($tokenId))->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_EXPIRED');

    expect($this->member->wallet->fresh()?->balance)->toBe(50000)
        ->and(Sale::query()->count())->toBe(0);
});

it('memvalidasi pembayaran saldo', function () {
    $tokenId = claimCode($this->kasir, issueCode($this->member), 16000)->json('data.id');
    $this->actingAs($this->kasir);
    $items = [['product_id' => $this->gula->id, 'quantity' => 1]];

    postSale(['items' => $items, 'payments' => [['method' => 'wallet', 'amount' => 15000, 'pay_token_id' => $tokenId], ['method' => 'cash', 'amount' => 1000, 'cash_received' => 1000]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['payments.0.amount']);

    postSale(['items' => $items, 'payments' => [['method' => 'wallet', 'amount' => 16000]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['payments.0.pay_token_id']);

    postSale(['items' => $items, 'payments' => [['method' => 'wallet', 'amount' => 8000, 'pay_token_id' => $tokenId], ['method' => 'wallet', 'amount' => 8000, 'pay_token_id' => $tokenId]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['payments.1.method']);

    postSale(['items' => $items, 'payments' => [['method' => 'cash', 'amount' => 16000, 'cash_received' => 16000, 'pay_token_id' => $tokenId]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['payments.0.pay_token_id']);

    postSale(['items' => $items, 'payments' => [['method' => 'wallet', 'amount' => 16000, 'pay_token_id' => $tokenId]]])->assertCreated();
});

it('gagal tanpa efek samping bila saldo berubah sebelum finalisasi', function () {
    $tokenId = claimCode($this->kasir, issueCode($this->member), 64000)->json('data.id');

    [$adjustment] = app(WalletService::class)->adjust($this->member->wallet, -45000, 'Koreksi saldo ganda', $this->admin, 'koreksi-ganda-1');
    expect($adjustment->balance_after)->toBe(5000);

    $this->actingAs($this->kasir);
    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 4]],
        'payments' => [['method' => 'wallet', 'amount' => 50000, 'pay_token_id' => $tokenId], ['method' => 'cash', 'amount' => 14000, 'cash_received' => 14000]],
    ])->assertConflict()->assertJsonPath('code', 'WALLET_INSUFFICIENT');

    expect(Sale::query()->count())->toBe(0)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20)
        ->and($this->member->wallet->fresh()?->balance)->toBe(5000)
        ->and(WalletPayToken::query()->findOrFail($tokenId)->status->value)->toBe('claimed');
});

it('membayar dengan QR tagihan yang disetujui anggota dengan PIN', function () {
    $this->actingAs($this->kasir);
    $old = $this->postJson('/api/v1/pos-bills', ['amount' => 1000])->assertCreated()->json('data');
    $bill = $this->postJson('/api/v1/pos-bills', ['amount' => 64000])
        ->assertCreated()
        ->assertJsonPath('data.status', 'waiting')
        ->json('data');

    $this->getJson("/api/v1/pos-bills/{$old['id']}")->assertJsonPath('data.status', 'cancelled');

    $this->actingAs($this->member->user);
    $this->getJson("/api/v1/me/pos-bills/{$bill['code']}")
        ->assertOk()
        ->assertJsonPath('data.cashier_name', $this->kasir->name)
        ->assertJsonPath('data.wallet_amount', 50000)
        ->assertJsonPath('data.remaining_amount', 14000)
        ->assertJsonPath('data.can_authorize', true);

    $this->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '999999'])
        ->assertUnprocessable()->assertJsonPath('code', 'PIN_INVALID');
    $this->postJson("/api/v1/me/pos-bills/{$old['code']}/authorize", ['pin' => '135790'])
        ->assertConflict()->assertJsonPath('code', 'POS_BILL_CLOSED');

    $this->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790'])
        ->assertOk()
        ->assertJsonPath('data.status', 'authorized')
        ->assertJsonPath('data.completed', null);
    expect($this->member->wallet->fresh()?->balance)->toBe(50000);

    $this->actingAs($this->kasir);
    $this->getJson("/api/v1/pos-bills/{$bill['id']}")
        ->assertJsonPath('data.status', 'authorized')
        ->assertJsonPath('data.member.member_number', $this->member->member_number)
        ->assertJsonPath('data.wallet_amount', 50000)
        ->assertJsonPath('data.remaining_amount', 14000);

    $sale = postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 4]],
        'payments' => [['method' => 'wallet', 'amount' => 50000, 'pos_bill_id' => $bill['id']], ['method' => 'cash', 'amount' => 14000, 'cash_received' => 14000]],
    ])->assertCreated()->assertJsonPath('data.member.id', $this->member->id)->json('data');

    $this->getJson("/api/v1/pos-bills/{$bill['id']}")
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.sale_number', $sale['number']);
    expect($this->member->wallet->fresh()?->balance)->toBe(0);

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$bill['code']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completed', [
            'sale_number' => $sale['number'],
            'sale_total' => 64000,
            'wallet_amount' => 50000,
            'balance_after' => 0,
            'credit_number' => null,
        ]);
    $other = memberWithBalance(1000);
    $this->actingAs($other->user)->getJson("/api/v1/me/pos-bills/{$bill['code']}")->assertNotFound();

    $this->actingAs($this->member->user)->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790'])
        ->assertConflict()->assertJsonPath('code', 'POS_BILL_CLOSED');
});

it('menolak QR tagihan yang kedaluwarsa atau dibatalkan', function () {
    $this->actingAs($this->kasir);
    $bill = $this->postJson('/api/v1/pos-bills', ['amount' => 16000])->json('data');
    $this->travel(301)->seconds();

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$bill['code']}")->assertJsonPath('data.status', 'expired');
    $this->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790'])
        ->assertUnprocessable()->assertJsonPath('code', 'POS_BILL_EXPIRED');

    $this->actingAs($this->kasir);
    $bill = $this->postJson('/api/v1/pos-bills', ['amount' => 16000])->json('data');
    $this->actingAs($this->member->user)->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790'])->assertOk();
    $this->actingAs($this->kasir)->postJson("/api/v1/pos-bills/{$bill['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
        'payments' => [['method' => 'wallet', 'amount' => 16000, 'pos_bill_id' => $bill['id']]],
    ])->assertConflict()->assertJsonPath('code', 'POS_BILL_CLOSED');

    // Kasir lain tidak bisa melihat tagihan ini.
    $this->actingAs(userWithRole(Role::Kasir))->getJson("/api/v1/pos-bills/{$bill['id']}")->assertForbidden();
    expect($this->member->wallet->fresh()?->balance)->toBe(50000)
        ->and(PosBill::query()->count())->toBe(2);
});

it('void dan retur mengembalikan saldo lewat refund, juga untuk anggota yang kini nonaktif', function () {
    $tokenId = claimCode($this->kasir, issueCode($this->member), 64000)->json('data.id');
    $this->actingAs($this->kasir);
    $sale = Sale::findOrFail(postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 4]],
        'payments' => [['method' => 'wallet', 'amount' => 50000, 'pay_token_id' => $tokenId], ['method' => 'cash', 'amount' => 14000, 'cash_received' => 14000]],
    ])->json('data.id'));

    $this->member->update(['status' => 'inactive']);

    reverseSale($sale, 'void', ['reason' => 'Salah input barang', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertOk()
        ->assertJsonPath('data.reversal.cash_refunded', 14000)
        ->assertJsonPath('data.reversal.wallet_refunded', 50000);

    $refund = WalletTransaction::query()->where('type', 'refund')->sole();
    expect($refund->amount)->toBe(50000)
        ->and($refund->reference_type)->toBe('sale_reversal')
        ->and($this->member->wallet->fresh()?->balance)->toBe(50000)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20)
        ->and(app(CashShiftService::class)->summarize($this->shift)['expected_cash'])->toBe(100000);

    // Anggota nonaktif tidak bisa memakai saldo.
    $this->member->update(['status' => 'active']);
    $code = issueCode($this->member);
    $this->member->update(['status' => 'inactive']);
    claimCode($this->kasir, $code, 1000)->assertForbidden()->assertJsonPath('code', 'MEMBER_INACTIVE');

    $this->artisan('wallet:check')->assertSuccessful();
});

it('memfilter daftar penjualan per anggota: hanya penjualan atas nama anggota itu', function () {
    $other = memberWithBalance(50000);

    $this->actingAs($this->kasir);
    postSale(cashSalePayload([[$this->gula, 1]], 16000))->assertCreated();

    foreach ([$this->member, $other] as $member) {
        $token = claimCode($this->kasir, issueCode($member), 16000)->json('data.id');
        test()->actingAs($this->kasir);
        postSale([
            'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
            'payments' => [['method' => 'wallet', 'amount' => 16000, 'pay_token_id' => $token]],
        ])->assertCreated();
    }

    $this->actingAs($this->kasir)->getJson('/api/v1/sales')->assertJsonPath('meta.total', 3);
    $this->getJson("/api/v1/sales?member_id={$this->member->id}")
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.total', 16000)
        ->assertJsonPath('data.0.member.id', $this->member->id)
        ->assertJsonPath('data.0.payments.0.method', 'wallet')
        ->assertJsonPath('data.0.items.0.product_id', $this->gula->id);
});
