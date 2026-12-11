<?php

use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PaymentNotification;
use App\Payments\PaymentGateway;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

const SERVER_KEY = 'SB-Mid-server-uji123';

beforeEach(function () {
    config([
        'koperasi.payments.gateway' => 'midtrans',
        'koperasi.payments.midtrans.server_key' => SERVER_KEY,
        'koperasi.payments.midtrans.is_production' => false,
    ]);
    app()->forgetInstance(PaymentGateway::class);

    $this->travelTo('2026-12-10 03:00:00');
    $this->kasir = userWithRole(Role::Kasir);
    openShiftFor($this->kasir, 0);
    // Status di gateway yang dikembalikan endpoint status Midtrans palsu; null = gateway tidak dapat dihubungi.
    $this->gatewayStatus = ['transaction_status' => 'pending', 'gross_amount' => '25000.00'];

    Http::fake([
        'api.sandbox.midtrans.com/v2/charge' => fn (Request $request) => Http::response([
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_id' => 'trx-'.$request['transaction_details']['order_id'],
            'order_id' => $request['transaction_details']['order_id'],
            'gross_amount' => $request['transaction_details']['gross_amount'].'.00',
            'payment_type' => 'qris',
            'transaction_status' => 'pending',
            'acquirer' => 'gopay',
            'actions' => [
                ['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/trx/qr-code'],
            ],
        ], 201),
        'api.sandbox.midtrans.com/v2/*/status' => fn () => $this->gatewayStatus === null ? throw new ConnectionException('timeout') : Http::response([
            'status_code' => '200',
            'transaction_id' => 'trx',
            ...$this->gatewayStatus,
        ]),
    ]);

    $this->payment = Payment::query()->findOrFail(
        $this->actingAs($this->kasir)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/qris-payments', ['amount' => 25000])
            ->assertCreated()
            ->assertJsonPath('data.qr_url', 'https://api.sandbox.midtrans.com/v2/qris/trx/qr-code')
            ->json('data.id'),
    );
    app('auth')->forgetGuards();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function midtransNotification(Payment $payment, string $status, string $statusCode = '200', array $overrides = []): array
{
    $grossAmount = $payment->amount.'.00';

    return [
        'transaction_time' => '2026-12-10 10:00:05',
        'transaction_status' => $status,
        'transaction_id' => 'trx',
        'status_code' => $statusCode,
        'signature_key' => hash('sha512', $payment->order_id.$statusCode.$grossAmount.SERVER_KEY),
        'payment_type' => 'qris',
        'order_id' => $payment->order_id,
        'gross_amount' => $grossAmount,
        'currency' => 'IDR',
        ...$overrides,
    ];
}

it('mengirim permintaan charge QRIS ke Midtrans dengan Basic auth server key', function () {
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.sandbox.midtrans.com/v2/charge'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode(SERVER_KEY.':'))
        && $request['payment_type'] === 'qris'
        && $request['transaction_details']['gross_amount'] === 25000
        && $request['qris']['acquirer'] === 'gopay');

    expect($this->payment->gateway_reference)->toBe('trx-'.$this->payment->order_id)
        ->and($this->payment->status)->toBe(PaymentStatus::Pending);
});

it('menandai lunas hanya setelah status dikonfirmasi gateway', function () {
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];

    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement'))
        ->assertOk();

    $payment = $this->payment->fresh();
    expect($payment?->status)->toBe(PaymentStatus::Paid)
        ->and($payment?->gateway_status)->toBe('settlement')
        ->and(PaymentNotification::query()->sole()->only(['signature_valid', 'result', 'payment_id']))
        ->toBe(['signature_valid' => true, 'result' => 'applied', 'payment_id' => $payment?->id]);

    Http::assertSent(fn (Request $request) => $request->method() === 'GET' && str_ends_with($request->url(), "/v2/{$this->payment->order_id}/status"));
});

it('notifikasi dengan signature valid tetapi status gateway belum lunas tidak menandai lunas', function () {
    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement'))->assertOk();

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and(PaymentNotification::query()->sole()->result)->toBe('no_change');
});

it('menolak signature salah dan tetap mencatat notifikasinya', function () {
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];

    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement', overrides: ['signature_key' => str_repeat('a', 128)]))
        ->assertForbidden()
        ->assertJsonPath('code', 'WEBHOOK_SIGNATURE_INVALID');

    // Signature dihitung dengan nominal lain (payload diubah).
    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement', overrides: ['gross_amount' => '1.00']))
        ->assertForbidden();

    $this->postJson('/api/v1/webhooks/midtrans', ['order_id' => $this->payment->order_id])->assertForbidden();

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and(PaymentNotification::query()->where('signature_valid', false)->where('result', 'signature_invalid')->count())->toBe(3);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/status'));
});

it('notifikasi ganda tidak menggandakan perubahan', function () {
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];
    $notification = midtransNotification($this->payment, 'settlement');

    $this->postJson('/api/v1/webhooks/midtrans', $notification)->assertOk();
    $paidAt = $this->payment->fresh()?->paid_at;

    $this->travel(1)->minutes();
    $this->postJson('/api/v1/webhooks/midtrans', $notification)->assertOk();
    // Notifikasi lama yang datang terlambat tidak membalik status lunas.
    $this->gatewayStatus = ['transaction_status' => 'expire', 'gross_amount' => '25000.00'];
    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'expire', '202'))->assertOk();

    $payment = $this->payment->fresh();
    expect($payment?->status)->toBe(PaymentStatus::Paid)
        ->and($payment?->paid_at?->equalTo($paidAt))->toBeTrue()
        ->and(PaymentNotification::query()->pluck('result')->all())->toBe(['applied', 'no_change', 'no_change']);
});

it('nominal dari gateway yang berbeda membuat pembayaran gagal dan tercatat di audit', function () {
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '2500.00'];

    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement'))->assertOk();

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Failed)
        ->and(AuditLog::query()->where('action', 'payment.amount_mismatch')->sole()->new_values)->toMatchArray(['gateway_amount' => 2500]);
});

it('pelunasan setelah QRIS kedaluwarsa tetap dicatat lunas dan diaudit', function () {
    $this->gatewayStatus = ['transaction_status' => 'expire', 'gross_amount' => '25000.00'];
    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'expire', '202'))->assertOk();
    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Expired);

    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];
    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement'))->assertOk();

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Paid)
        ->and(AuditLog::query()->where('action', 'payment.late_settlement')->count())->toBe(1);
});

it('order yang tidak dikenal diterima tanpa efek', function () {
    $other = new Payment(['order_id' => 'QRS-TIDAK-ADA', 'amount' => 1000]);

    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($other, 'settlement'))->assertOk();

    expect(PaymentNotification::query()->sole()->result)->toBe('unknown_order');
});

it('gateway tidak dapat dihubungi saat konfirmasi memberi 502 agar notifikasi dikirim ulang', function () {
    $this->gatewayStatus = null;

    $this->postJson('/api/v1/webhooks/midtrans', midtransNotification($this->payment, 'settlement'))
        ->assertStatus(502)
        ->assertJsonPath('code', 'PAYMENT_GATEWAY_ERROR');

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Pending)
        ->and(PaymentNotification::query()->sole()->result)->toBe('gateway_unreachable');
});

it('polling kasir menyinkronkan status dari Midtrans tanpa webhook', function () {
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];
    $this->travel(5)->seconds();

    $this->actingAs($this->kasir)->getJson("/api/v1/qris-payments/{$this->payment->id}")
        ->assertJsonPath('data.status', 'paid');
});

it('pembatalan yang ditolak Midtrans memakai status terkini', function () {
    Http::fake([
        'api.sandbox.midtrans.com/v2/*/cancel' => Http::response(['status_code' => '412', 'status_message' => 'Merchant cannot modify the status of the transaction'], 412),
    ]);
    $this->gatewayStatus = ['transaction_status' => 'settlement', 'gross_amount' => '25000.00'];

    $this->actingAs($this->kasir)->postJson("/api/v1/qris-payments/{$this->payment->id}/cancel")
        ->assertConflict()
        ->assertJsonPath('code', 'QRIS_PAYMENT_PAID');

    expect($this->payment->fresh()?->status)->toBe(PaymentStatus::Paid);
});
