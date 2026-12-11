<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Services\CashShiftService;
use App\Services\QrisPaymentService;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['koperasi.payments.gateway' => 'fake']);
    $this->travelTo('2026-12-11 03:00:00');
    $this->admin = userWithRole(Role::Admin);
    $this->kasir = userWithRole(Role::Kasir);
    $this->member = memberWithBalance(100000);
    $this->gula = productWithStock(5, ['selling_price' => 16000, 'is_online' => true]);
    $this->teh = productWithStock(10, ['selling_price' => 5000, 'is_online' => true]);
});

/**
 * @param  list<array{0: Product, 1: int}>  $lines
 * @param  array<string, mixed>  $extra
 */
function checkout(array $lines, string $method, array $extra = [], ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson('/api/v1/me/orders', [
        'items' => array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
        'payment_method' => $method,
        ...($method === 'wallet' ? ['pin' => '135790'] : []),
        ...$extra,
    ]);
}

function orderGateway(): FakeGateway
{
    $gateway = app(PaymentGateway::class);
    assert($gateway instanceof FakeGateway);

    return $gateway;
}

function stockAvailable(Product $product): int
{
    return test()->getJson('/api/v1/catalog/products?q='.urlencode($product->name))->json('data.0.stock_available');
}

describe('katalog', function () {
    it('hanya menampilkan produk online aktif dengan stok tersedia setelah reservasi', function () {
        productWithStock(5, ['name' => 'Rahasia Gudang', 'is_online' => false]);
        $this->actingAs($this->member->user);

        $this->getJson('/api/v1/catalog/products')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.purchase_price')
            ->assertJsonMissingPath('data.0.stock_on_hand');

        checkout([[$this->gula, 3]], 'pay_at_store')->assertCreated();

        expect(stockAvailable($this->gula))->toBe(2);
        expect($this->gula->refresh()->stock_on_hand)->toBe(5);

        $this->getJson('/api/v1/store')->assertOk()->assertJsonPath('data.qris_reservation_minutes', 30);
    });

    it('menyaring produk yang masih ada stok', function () {
        $this->actingAs($this->member->user);
        checkout([[$this->gula, 5]], 'pay_at_store')->assertCreated();

        $this->getJson('/api/v1/catalog/products?in_stock=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->teh->id);
    });
});

describe('checkout', function () {
    it('membayar dengan saldo: saldo dipotong, pesanan paid, stok fisik belum berubah', function () {
        $this->actingAs($this->member->user);

        $data = checkout([[$this->gula, 2], [$this->teh, 1]], 'wallet')
            ->assertCreated()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.total', 37000)
            ->assertJsonPath('data.number', 'ORD-261211001')
            ->json('data');

        expect($data['pickup_code'])->toMatch('/^\d{4}$/');
        expect($this->member->wallet->refresh()->balance)->toBe(63000);
        expect($this->gula->refresh()->stock_on_hand)->toBe(5);
        expect(stockAvailable($this->gula))->toBe(3);
    });

    it('mengabaikan harga dari klien dan mengulang dengan Idempotency-Key yang sama', function () {
        $this->actingAs($this->member->user);
        $key = (string) Str::uuid();

        $first = checkout([[$this->gula, 1]], 'wallet', ['total' => 1, 'items.0.unit_price' => 1], $key)->assertCreated()->json('data.id');
        checkout([[$this->gula, 1]], 'wallet', [], $key)->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
        checkout([[$this->gula, 2]], 'wallet', [], $key)->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

        expect(Order::count())->toBe(1);
        expect($this->member->wallet->refresh()->balance)->toBe(84000);
    });

    it('menolak saldo yang tidak menutup seluruh total', function () {
        $poor = memberWithBalance(10000);
        $this->actingAs($poor->user);

        checkout([[$this->gula, 1]], 'wallet')->assertConflict()->assertJsonPath('code', 'WALLET_INSUFFICIENT');
        expect(Order::count())->toBe(0);
    });

    it('menolak PIN salah tanpa membuat pesanan', function () {
        $this->actingAs($this->member->user);

        checkout([[$this->gula, 1]], 'wallet', ['pin' => '000000'])->assertJsonPath('code', 'PIN_INVALID');
        expect(Order::count())->toBe(0);
    });

    it('menolak stok yang sudah dipesan orang lain', function () {
        $this->actingAs($this->member->user);
        checkout([[$this->gula, 4]], 'pay_at_store')->assertCreated();

        $other = memberWithBalance(0, null);
        $this->actingAs($other->user);
        checkout([[$this->gula, 2]], 'pay_at_store')->assertConflict()->assertJsonPath('code', 'STOCK_INSUFFICIENT');
        $this->postJson('/api/v1/me/orders/preview', ['items' => [['product_id' => $this->gula->id, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('data.total', 16000);
    });

    it('menolak produk yang tidak dijual online', function () {
        $offline = productWithStock(5, ['is_online' => false]);
        $this->actingAs($this->member->user);

        checkout([[$offline, 1]], 'pay_at_store')->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');
    });

    it('wajib anggota dan Idempotency-Key', function () {
        $this->actingAs($this->kasir);
        checkout([[$this->gula, 1]], 'pay_at_store')->assertForbidden();

        $this->actingAs($this->member->user);
        $this->withoutHeader('Idempotency-Key')->postJson('/api/v1/me/orders', [
            'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
            'payment_method' => 'pay_at_store',
        ])->assertUnprocessable();
    });
});

describe('kasir menjual stok yang dipesan', function () {
    it('menolak penjualan kasir yang memakai stok reservasi', function () {
        $this->actingAs($this->member->user);
        checkout([[$this->gula, 4]], 'wallet')->assertCreated();

        $this->actingAs($this->kasir);
        openShiftFor($this->kasir);
        postSale(cashSalePayload([[$this->gula, 2]], 32000))->assertConflict()->assertJsonPath('code', 'STOCK_INSUFFICIENT');
        postSale(cashSalePayload([[$this->gula, 1]], 16000))->assertCreated();
    });

    it('melepas reservasi pesanan yang lewat batas tanpa menunggu cron', function () {
        $this->actingAs($this->member->user);
        checkout([[$this->gula, 5]], 'pay_at_store')->assertCreated();

        $this->travel(121)->minutes();
        $this->actingAs($this->kasir);
        openShiftFor($this->kasir);
        postSale(cashSalePayload([[$this->gula, 5]], 80000))->assertCreated();
    });
});

describe('alur status dan serah terima', function () {
    it('menyiapkan, menyiapkan diambil, dan menyerahkan pesanan saldo dengan kode ambil', function () {
        $this->actingAs($this->member->user);
        $data = checkout([[$this->gula, 2]], 'wallet')->assertCreated()->json('data');

        $this->actingAs($this->kasir);
        $this->getJson("/api/v1/orders/{$data['id']}")->assertOk()->assertJsonPath('data.pickup_code', null)->assertJsonPath('data.member.id', $this->member->id);
        $this->postJson("/api/v1/orders/{$data['id']}/status", ['status' => 'preparing'])->assertOk()->assertJsonPath('data.status', 'preparing');
        $this->postJson("/api/v1/orders/{$data['id']}/status", ['status' => 'preparing'])->assertConflict()->assertJsonPath('code', 'ORDER_INVALID_TRANSITION');
        $this->postJson("/api/v1/orders/{$data['id']}/status", ['status' => 'ready_for_pickup'])->assertOk();

        $wrong = $data['pickup_code'] === '0000' ? '1111' : '0000';
        $this->postJson("/api/v1/orders/{$data['id']}/complete", ['pickup_code' => $wrong])->assertUnprocessable()->assertJsonPath('code', 'PICKUP_CODE_INVALID');

        $this->postJson("/api/v1/orders/{$data['id']}/complete", ['pickup_code' => $data['pickup_code']])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonCount(4, 'data.history');

        $sale = Sale::query()->where('order_id', $data['id'])->firstOrFail();
        expect($sale->source->value)->toBe('online')
            ->and($sale->cash_shift_id)->toBeNull()
            ->and($sale->total)->toBe(32000)
            ->and($sale->payments()->first()?->method->value)->toBe('wallet');
        expect($this->gula->refresh()->stock_on_hand)->toBe(3);
        expect(stockAvailable($this->gula))->toBe(3);

        $this->postJson("/api/v1/orders/{$data['id']}/complete", ['pickup_code' => $data['pickup_code']])->assertConflict();

        // Penjualan tanpa shift tidak bisa di-void; pakai retur.
        $this->actingAs($this->admin);
        reverseSale($sale, 'void', ['reason' => 'Salah input pesanan'])->assertConflict()->assertJsonPath('code', 'VOID_NOT_ALLOWED');
    });

    it('menyembunyikan kode ambil setelah selesai dan dari anggota lain', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'wallet')->assertCreated()->json('data.id');

        $other = memberWithBalance(0, null);
        $this->actingAs($other->user);
        $this->getJson("/api/v1/me/orders/{$id}")->assertNotFound();
        $this->getJson('/api/v1/me/orders')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->member->user);
        $this->getJson('/api/v1/me/orders')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/orders')->assertForbidden();
    });

    it('menolak serah terima pesanan bayar di toko lewat endpoint pesanan', function () {
        $this->actingAs($this->member->user);
        $data = checkout([[$this->gula, 1]], 'pay_at_store')->assertCreated()->json('data');

        $this->actingAs($this->kasir);
        $this->postJson("/api/v1/orders/{$data['id']}/complete", ['pickup_code' => $data['pickup_code']])
            ->assertConflict()->assertJsonPath('code', 'ORDER_NOT_PAYABLE');
    });
});

describe('bayar di toko', function () {
    beforeEach(function () {
        $this->actingAs($this->member->user);
        $this->order = checkout([[$this->gula, 2], [$this->teh, 1]], 'pay_at_store')->assertCreated()->json('data');
        $this->actingAs($this->kasir);
        $this->shift = openShiftFor($this->kasir);
    });

    it('membayar tunai di kasir: pesanan selesai dan stok berkurang', function () {
        postSale([
            'order_id' => $this->order['id'],
            'pickup_code' => $this->order['pickup_code'],
            'payments' => [['method' => 'cash', 'amount' => 37000, 'cash_received' => 50000]],
        ])->assertCreated()->assertJsonPath('data.source', 'online')->assertJsonPath('data.total', 37000)->assertJsonPath('data.order.number', $this->order['number']);

        $order = Order::findOrFail($this->order['id']);
        expect($order->status)->toBe(OrderStatus::Completed)
            ->and($order->histories()->pluck('status')->map->value->all())->toBe(['pending_payment', 'paid', 'completed']);
        expect($this->gula->refresh()->stock_on_hand)->toBe(3);
        expect(app(CashShiftService::class)->summarize($this->shift)['cash_in'])->toBe(37000);
    });

    it('menolak item, kode ambil salah, dan total yang tidak cocok', function () {
        postSale([
            'order_id' => $this->order['id'],
            'pickup_code' => $this->order['pickup_code'],
            'items' => [['product_id' => $this->gula->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 16000, 'cash_received' => 16000]],
        ])->assertUnprocessable()->assertJsonValidationErrors('order_id');

        $wrong = $this->order['pickup_code'] === '0000' ? '1111' : '0000';
        postSale(['order_id' => $this->order['id'], 'pickup_code' => $wrong, 'payments' => [['method' => 'cash', 'amount' => 37000, 'cash_received' => 37000]]])
            ->assertJsonPath('code', 'PICKUP_CODE_INVALID');

        postSale(['order_id' => $this->order['id'], 'pickup_code' => $this->order['pickup_code'], 'payments' => [['method' => 'cash', 'amount' => 1000, 'cash_received' => 1000]]])
            ->assertJsonPath('code', 'PAYMENT_TOTAL_MISMATCH');

        expect(Sale::count())->toBe(0);
    });

    it('menolak pesanan yang lewat batas', function () {
        $this->travel(121)->minutes();
        postSale(['order_id' => $this->order['id'], 'pickup_code' => $this->order['pickup_code'], 'payments' => [['method' => 'cash', 'amount' => 37000, 'cash_received' => 37000]]])
            ->assertConflict()->assertJsonPath('code', 'ORDER_EXPIRED');
    });

    it('menolak kode bayar saldo milik anggota lain', function () {
        $other = memberWithBalance(50000);
        $this->actingAs($other->user);
        $code = $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');

        $this->actingAs($this->kasir);
        $this->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 37000, 'order_id' => $this->order['id']])
            ->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_NOT_OWNER');

        $token = $this->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 37000])->assertOk()->json('data');
        postSale([
            'order_id' => $this->order['id'],
            'pickup_code' => $this->order['pickup_code'],
            'payments' => [['method' => 'wallet', 'amount' => 37000, 'pay_token_id' => $token['id']]],
        ])->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_NOT_OWNER');
    });

    it('membayar dengan kode bayar milik pemesan', function () {
        $this->actingAs($this->member->user);
        $code = $this->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');

        $this->actingAs($this->kasir);
        $token = $this->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 37000, 'order_id' => $this->order['id']])->assertOk()->json('data');
        postSale([
            'order_id' => $this->order['id'],
            'pickup_code' => $this->order['pickup_code'],
            'payments' => [['method' => 'wallet', 'amount' => 37000, 'pay_token_id' => $token['id']]],
        ])->assertCreated();

        expect($this->member->wallet->refresh()->balance)->toBe(63000);
    });

    it('membatasi QR tagihan pesanan untuk anggota pemesan', function () {
        $bill = $this->postJson('/api/v1/pos-bills', ['amount' => 37000, 'order_id' => $this->order['id']])->assertCreated()->json('data');

        $other = memberWithBalance(50000);
        $this->actingAs($other->user);
        $this->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790'])
            ->assertUnprocessable()->assertJsonPath('code', 'PAY_CODE_NOT_OWNER');
    });
});

describe('QRIS pesanan', function () {
    it('membuat QRIS, menjadi paid saat lunas, lalu diserahkan', function () {
        $this->actingAs($this->member->user);
        $data = checkout([[$this->gula, 1]], 'qris')
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_payment')
            ->assertJsonPath('data.reservation_expires_at', '2026-12-11T03:30:00+00:00')
            ->json('data');
        expect($data['qris']['qr_string'])->toStartWith('FAKE-QRIS|');

        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);
        $this->travel(5)->seconds();

        $this->getJson("/api/v1/me/orders/{$data['id']}")->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.qris', null);

        // Anggota tidak dapat membatalkan pesanan QRIS yang sudah dibayar.
        $this->postJson("/api/v1/me/orders/{$data['id']}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        $this->actingAs($this->kasir);
        $this->postJson("/api/v1/orders/{$data['id']}/complete", ['pickup_code' => $data['pickup_code']])->assertOk();

        $sale = Sale::query()->where('order_id', $data['id'])->firstOrFail();
        expect($sale->payments()->first()?->payment_id)->toBe($payment->id)
            ->and($payment->refresh()->sale_id)->toBe($sale->id);
    });

    it('tidak bisa dipakai sebagai QRIS kasir', function () {
        $this->actingAs($this->member->user);
        checkout([[$this->gula, 1]], 'qris')->assertCreated();
        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);

        $this->actingAs($this->kasir);
        openShiftFor($this->kasir);
        postSale(cashSalePayload([[$this->teh, 1]], 5000, overrides: ['payments' => [['method' => 'qris', 'amount' => 16000, 'qris_payment_id' => $payment->id]]]))
            ->assertJsonPath('code', 'QRIS_PAYMENT_INVALID');
    });

    it('kedaluwarsa lewat cron dan membatalkan QRIS di gateway', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');

        $this->travel(31)->minutes();
        $this->artisan('orders:expire')->assertSuccessful();

        $order = Order::findOrFail($id);
        expect($order->status)->toBe(OrderStatus::Expired)
            ->and($order->payment?->status)->toBe(PaymentStatus::Expired);
        $this->getJson("/api/v1/me/orders/{$id}")->assertJsonPath('data.status', 'expired');
    });

    it('mencatat pelunasan yang terlambat untuk pesanan yang sudah kedaluwarsa', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');
        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();

        $this->travel(31)->minutes();
        Order::findOrFail($id)->transitionTo(OrderStatus::Expired);
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);
        app(QrisPaymentService::class)->sync($payment->refresh(), force: true);

        expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Expired);
        expect(AuditLog::query()->where('action', 'order.late_payment')->count())->toBe(1);
    });

    it('menerima pelunasan tepat setelah batas bila stok masih ada', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');
        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();

        $this->travel(31)->minutes();
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);
        $this->artisan('orders:expire')->assertSuccessful();

        expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Paid);
    });
});

describe('pembatalan', function () {
    it('anggota membatalkan pesanan saldo dan saldo dikembalikan', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 2]], 'wallet')->assertCreated()->json('data.id');

        $this->postJson("/api/v1/me/orders/{$id}/cancel")
            ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.wallet_refunded', 32000)->assertJsonPath('data.pickup_code', null);

        expect($this->member->wallet->refresh()->balance)->toBe(100000);
        expect(stockAvailable($this->gula))->toBe(5);
        expect(AuditLog::query()->where('action', 'order.cancelled')->count())->toBe(1);
        $this->postJson("/api/v1/me/orders/{$id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
    });

    it('anggota tidak bisa membatalkan pesanan yang sedang disiapkan; admin bisa dengan alasan', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 2]], 'wallet')->assertCreated()->json('data.id');

        $this->actingAs($this->kasir);
        $this->postJson("/api/v1/orders/{$id}/status", ['status' => 'preparing'])->assertOk();
        $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Stok rusak'])->assertForbidden();

        $this->actingAs($this->member->user);
        $this->postJson("/api/v1/me/orders/{$id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        $this->actingAs($this->admin);
        $this->postJson("/api/v1/orders/{$id}/cancel")->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Stok rusak'])->assertOk()->assertJsonPath('data.cancel_reason', 'Stok rusak');
        expect($this->member->wallet->refresh()->balance)->toBe(100000);
    });

    it('admin membatalkan pesanan QRIS lunas dengan pengembalian tunai dari shift', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');
        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);
        $this->travel(5)->seconds();
        $this->getJson("/api/v1/me/orders/{$id}")->assertJsonPath('data.status', 'paid');

        $this->actingAs($this->admin);
        $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Barang habis'])->assertConflict()->assertJsonPath('code', 'SHIFT_NOT_OPEN');

        $shift = openShiftFor($this->admin, 100000);
        $this->postJson("/api/v1/orders/{$id}/cancel", ['reason' => 'Barang habis'])->assertOk()->assertJsonPath('data.qris_refunded_cash', 16000);

        $summary = app(CashShiftService::class)->summarize($shift);
        expect($summary['cash_out'])->toBe(16000)
            ->and($summary['order_refunds_cash'])->toBe(16000)
            ->and($summary['expected_cash'])->toBe(84000);
    });

    it('anggota membatalkan QRIS yang belum dibayar dan QRIS dibatalkan di gateway', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');

        $this->postJson("/api/v1/me/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.wallet_refunded', 0);
        expect(Payment::query()->where('payable_type', 'order')->firstOrFail()->status)->toBe(PaymentStatus::Cancelled);
    });

    it('pembatalan QRIS yang ternyata sudah dibayar membuat pesanan paid', function () {
        $this->actingAs($this->member->user);
        $id = checkout([[$this->gula, 1]], 'qris')->assertCreated()->json('data.id');
        $payment = Payment::query()->where('payable_type', 'order')->firstOrFail();
        orderGateway()->simulate($payment->order_id, PaymentStatus::Paid);

        $this->postJson("/api/v1/me/orders/{$id}/cancel")->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');
        expect(Order::findOrFail($id)->status)->toBe(OrderStatus::Paid);
    });
});

it('tidak menulis mutasi stok untuk reservasi', function () {
    $this->actingAs($this->member->user);
    checkout([[$this->gula, 2]], 'wallet')->assertCreated();
    checkout([[$this->teh, 1]], 'pay_at_store')->assertCreated();

    expect(StockMovement::query()->where('type', '!=', 'opening_stock')->count())->toBe(0);
    expect(User::query()->count())->toBeGreaterThan(0);
});

describe('detail katalog dan daftar pesanan', function () {
    it('menampilkan detail produk katalog dengan penanda stok menipis', function () {
        $hidden = productWithStock(5, ['is_online' => false]);
        $inactive = productWithStock(5, ['is_online' => true, 'is_active' => false]);
        $this->actingAs($this->member->user);

        // min_stock bawaan 5: gula (5) menipis, teh (10) aman.
        $this->getJson("/api/v1/catalog/products/{$this->gula->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $this->gula->id)
            ->assertJsonPath('data.stock_available', 5)
            ->assertJsonPath('data.is_low_stock', true)
            ->assertJsonMissingPath('data.purchase_price');
        $this->getJson("/api/v1/catalog/products/{$this->teh->id}")->assertJsonPath('data.is_low_stock', false);

        checkout([[$this->gula, 5]], 'pay_at_store')->assertCreated();
        $this->getJson("/api/v1/catalog/products/{$this->gula->id}")
            ->assertJsonPath('data.in_stock', false)
            ->assertJsonPath('data.is_low_stock', false);

        $this->getJson("/api/v1/catalog/products/{$hidden->id}")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->getJson("/api/v1/catalog/products/{$inactive->id}")->assertNotFound();
    });

    it('memuat barang di daftar pesanan dan memisahkan pesanan berjalan dari yang selesai', function () {
        $other = memberWithBalance(100000);

        $this->actingAs($this->member->user);
        $paid = checkout([[$this->gula, 1]], 'wallet')->assertCreated()->json('data.id');
        $expired = checkout([[$this->teh, 2]], 'pay_at_store')->assertCreated()->json('data.id');
        $this->actingAs($other->user);
        checkout([[$this->teh, 1]], 'wallet')->assertCreated();

        $this->travel(121)->minutes();

        $this->actingAs($this->member->user);
        $mine = collect($this->getJson('/api/v1/me/orders')->assertJsonCount(2, 'data')->json('data'))->keyBy('id');
        expect($mine[$expired]['items'])->toHaveCount(1)->and($mine[$expired]['items'][0]['quantity'])->toBe(2);
        $this->getJson('/api/v1/me/orders?active=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $paid);
        $this->getJson('/api/v1/me/orders?active=0')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $expired)->assertJsonPath('data.0.status', 'expired');
        // Anggota tidak bisa melihat pesanan anggota lain lewat member_id.
        $this->getJson("/api/v1/me/orders?member_id={$other->id}")->assertJsonCount(2, 'data');

        $this->actingAs($this->admin);
        expect(collect($this->getJson('/api/v1/orders')->assertJsonPath('meta.total', 3)->json('data'))->every(fn (array $o) => count($o['items']) === 1))->toBeTrue();
        $this->getJson("/api/v1/orders?member_id={$this->member->id}")->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/orders?member_id={$this->member->id}&active=1")->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/orders?active=1')->assertJsonPath('meta.total', 2);
    });
});
