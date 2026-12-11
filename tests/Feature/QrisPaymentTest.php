<?php

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\Sale;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Services\CashShiftService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['koperasi.payments.gateway' => 'fake']);
    $this->travelTo('2026-12-10 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    $this->shift = openShiftFor($this->kasir, 100000);
    $this->gula = productWithStock(20, ['selling_price' => 16000]);
    $this->actingAs($this->kasir);
});

function createQris(int $amount, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson('/api/v1/qris-payments', ['amount' => $amount]);
}

function fakeGateway(): FakeGateway
{
    $gateway = app(PaymentGateway::class);
    assert($gateway instanceof FakeGateway);

    return $gateway;
}

/**
 * QRIS yang sudah dibayar pelanggan; mengembalikan ID-nya.
 */
function paidQris(int $amount): int
{
    $data = createQris($amount)->assertCreated()->json('data');
    fakeGateway()->simulate($data['order_id'], PaymentStatus::Paid);
    test()->travel(5)->seconds();
    test()->getJson("/api/v1/qris-payments/{$data['id']}")->assertJsonPath('data.status', 'paid');

    return $data['id'];
}

it('membuat QRIS pending dan memantau sampai lunas', function () {
    $data = createQris(32000)
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.amount', 32000)
        ->assertJsonPath('data.expires_at', '2026-12-10T03:15:00+00:00')
        ->json('data');

    expect($data['qr_string'])->toStartWith('FAKE-QRIS|')
        ->and($data['order_id'])->toStartWith('QRS-');

    // Status dari gateway hanya ditanyakan ulang setelah jeda sinkronisasi.
    fakeGateway()->simulate($data['order_id'], PaymentStatus::Paid);
    $this->getJson("/api/v1/qris-payments/{$data['id']}")->assertJsonPath('data.status', 'pending');

    $this->travel(5)->seconds();
    $this->getJson("/api/v1/qris-payments/{$data['id']}")
        ->assertOk()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.paid_at', '2026-12-10T03:00:05+00:00');
});

it('membuat QRIS butuh shift terbuka dan peran kasir', function () {
    $this->actingAs(userWithRole(Role::Kasir));
    createQris(10000)->assertConflict()->assertJsonPath('code', 'SHIFT_NOT_OPEN');

    $this->actingAs(memberWithBalance(0)->user);
    createQris(10000)->assertForbidden();

    $this->actingAs($this->kasir);
    createQris(0)->assertUnprocessable()->assertJsonValidationErrors('amount');
    $this->withoutHeader('Idempotency-Key')->postJson('/api/v1/qris-payments', ['amount' => 1000])->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

    expect(Payment::query()->count())->toBe(0);
});

it('Idempotency-Key yang sama mengembalikan QRIS yang sama', function () {
    $first = createQris(25000, 'qris-kunci-0001')->assertCreated()->json('data.id');

    createQris(25000, 'qris-kunci-0001')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $first);

    createQris(26000, 'qris-kunci-0001')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(Payment::query()->count())->toBe(1);
});

it('hanya pembuat atau admin yang dapat melihat dan membatalkan QRIS', function () {
    $id = createQris(10000)->json('data.id');

    $this->actingAs(userWithRole(Role::Kasir))->getJson("/api/v1/qris-payments/{$id}")->assertForbidden();
    $this->actingAs(userWithRole(Role::Kasir))->postJson("/api/v1/qris-payments/{$id}/cancel")->assertForbidden();
    $this->actingAs(memberWithBalance(0)->user)->getJson("/api/v1/qris-payments/{$id}")->assertForbidden();
    $this->actingAs($this->admin)->getJson("/api/v1/qris-payments/{$id}")->assertOk();
});

it('membatalkan QRIS yang belum dibayar; yang telanjur lunas tidak bisa dibatalkan', function () {
    $pending = createQris(10000)->json('data');
    $this->postJson("/api/v1/qris-payments/{$pending['id']}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $paid = createQris(12000)->json('data');
    // Pelanggan membayar tepat sebelum kasir membatalkan: gateway menolak pembatalan.
    fakeGateway()->simulate($paid['order_id'], PaymentStatus::Paid);
    $this->postJson("/api/v1/qris-payments/{$paid['id']}/cancel")
        ->assertConflict()
        ->assertJsonPath('code', 'QRIS_PAYMENT_PAID');

    expect(Payment::query()->find($paid['id'])?->status)->toBe(PaymentStatus::Paid);
});

it('QRIS yang lewat masa berlaku dibatalkan di gateway dan menjadi expired', function () {
    $data = createQris(10000)->json('data');

    $this->travel(16)->minutes();
    $this->getJson("/api/v1/qris-payments/{$data['id']}")->assertJsonPath('data.status', 'expired');

    expect(fakeGateway()->status($data['order_id'])->status)->toBe(PaymentStatus::Cancelled);

    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
        'payments' => [
            ['method' => 'qris', 'amount' => 10000, 'qris_payment_id' => $data['id']],
            ['method' => 'cash', 'amount' => 6000, 'cash_received' => 6000],
        ],
    ])->assertUnprocessable()->assertJsonPath('code', 'QRIS_PAYMENT_INVALID');
});

it('gangguan gateway saat membuat QRIS memberi 502 dan pembayaran gagal', function () {
    config([
        'koperasi.payments.gateway' => 'midtrans',
        'koperasi.payments.midtrans.server_key' => 'SB-Mid-server-uji',
    ]);
    app()->forgetInstance(PaymentGateway::class);
    Http::fake(['api.sandbox.midtrans.com/*' => Http::response(['status_code' => '500', 'status_message' => 'Sorry, we encountered internal server error.'], 500)]);

    createQris(10000)->assertStatus(502)->assertJsonPath('code', 'PAYMENT_GATEWAY_ERROR');

    expect(Payment::query()->sole()->status)->toBe(PaymentStatus::Failed);
});

it('membayar penjualan dengan QRIS + tunai; QRIS tidak bisa dipakai dua kali', function () {
    $qrisId = paidQris(40000);

    $sale = postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 3]],
        'payments' => [
            ['method' => 'qris', 'amount' => 40000, 'qris_payment_id' => $qrisId],
            ['method' => 'cash', 'amount' => 8000, 'cash_received' => 10000],
        ],
    ])->assertCreated()
        ->assertJsonPath('data.total', 48000)
        ->assertJsonPath('data.payments.0.method', 'qris')
        ->assertJsonPath('data.payments.0.qris_payment_id', $qrisId)
        ->assertJsonPath('data.payments.1.change_amount', 2000)
        ->json('data');

    $this->getJson("/api/v1/qris-payments/{$qrisId}")->assertJsonPath('data.sale_number', $sale['number']);

    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 2], ['product_id' => productWithStock(5, ['selling_price' => 8000])->id, 'quantity' => 1]],
        'payments' => [
            ['method' => 'qris', 'amount' => 40000, 'qris_payment_id' => $qrisId],
        ],
    ])->assertConflict()->assertJsonPath('code', 'QRIS_PAYMENT_USED');

    $summary = app(CashShiftService::class)->summarize($this->shift->fresh());
    expect($summary['payments']['qris'])->toBe(40000)
        ->and($summary['cash_in'])->toBe(8000)
        ->and($summary['qris_unallocated'])->toBe(['count' => 0, 'amount' => 0]);
});

it('menolak QRIS yang belum lunas, milik kasir lain, atau nominalnya berbeda', function () {
    $payload = fn (int $id, int $amount) => [
        'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
        'payments' => [['method' => 'qris', 'amount' => $amount, 'qris_payment_id' => $id]],
    ];

    $pending = createQris(16000)->json('data.id');
    postSale($payload($pending, 16000))->assertConflict()->assertJsonPath('code', 'QRIS_PAYMENT_NOT_PAID');

    $paid = paidQris(15000);
    postSale($payload($paid, 16000))->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('payments.0.amount');

    $kasirLain = userWithRole(Role::Kasir);
    openShiftFor($kasirLain, 0);
    $this->actingAs($kasirLain);
    postSale($payload($paid, 15000))->assertUnprocessable()->assertJsonPath('code', 'QRIS_PAYMENT_INVALID');

    $this->actingAs($this->kasir);
    postSale(['items' => [['product_id' => $this->gula->id, 'quantity' => 1]], 'payments' => [['method' => 'qris', 'amount' => 16000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('payments.0.qris_payment_id');
    postSale(['items' => [['product_id' => $this->gula->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 16000, 'cash_received' => 16000, 'qris_payment_id' => $paid]]])
        ->assertUnprocessable()->assertJsonValidationErrors('payments.0.qris_payment_id');

    expect($this->gula->fresh()?->stock_on_hand)->toBe(20);
});

it('menggabungkan saldo, QRIS, dan tunai dalam satu penjualan', function () {
    $member = memberWithBalance(20000);
    $code = $this->actingAs($member->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->json('data.code');

    $this->actingAs($this->kasir);
    $qrisId = paidQris(25000);
    $tokenId = $this->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 23000])
        ->assertOk()->assertJsonPath('data.wallet_amount', 20000)->json('data.id');

    postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 3]],
        'payments' => [
            ['method' => 'wallet', 'amount' => 20000, 'pay_token_id' => $tokenId],
            ['method' => 'qris', 'amount' => 25000, 'qris_payment_id' => $qrisId],
            ['method' => 'cash', 'amount' => 3000, 'cash_received' => 5000],
        ],
    ])->assertCreated()->assertJsonPath('data.member.id', $member->id);

    expect($member->wallet->fresh()?->balance)->toBe(0);
});

it('void penjualan QRIS mengembalikan porsi QRIS secara tunai dari kas', function () {
    $qrisId = paidQris(30000);
    $sale = postSale([
        'items' => [['product_id' => $this->gula->id, 'quantity' => 2]],
        'payments' => [
            ['method' => 'qris', 'amount' => 30000, 'qris_payment_id' => $qrisId],
            ['method' => 'cash', 'amount' => 2000, 'cash_received' => 2000],
        ],
    ])->assertCreated()->json('data');

    reverseSale(Sale::query()->findOrFail($sale['id']), 'void', ['reason' => 'Pembeli batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertOk()
        ->assertJsonPath('data.reversal.cash_refunded', 2000)
        ->assertJsonPath('data.reversal.qris_refunded_cash', 30000);

    $summary = app(CashShiftService::class)->summarize($this->shift->fresh());
    expect($summary['cash_in'])->toBe(2000)
        ->and($summary['cash_out'])->toBe(32000)
        ->and($summary['expected_cash'])->toBe(100000 + 2000 - 32000)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20);

    expect(AuditLog::query()->where('action', 'sale.voided')->sole()->new_values)->toMatchArray(['qris_refunded_cash' => 30000]);
});

it('ringkasan shift menampilkan QRIS lunas yang belum dipakai penjualan', function () {
    paidQris(12000);
    createQris(5000);

    $this->getJson('/api/v1/shifts/current')
        ->assertJsonPath('data.summary.qris_unallocated.count', 1)
        ->assertJsonPath('data.summary.qris_unallocated.amount', 12000);
});
