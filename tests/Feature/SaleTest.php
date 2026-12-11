<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\HeldCart;
use App\Models\Sale;
use App\Models\StockMovement;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    $this->beras = productWithStock(10, ['name' => 'Beras 5 kg', 'purchase_price' => 60000, 'selling_price' => 72500]);
    $this->gula = productWithStock(20, ['name' => 'Gula 1 kg', 'purchase_price' => 14000, 'selling_price' => 16000]);
    $this->actingAs($this->kasir);
});

it('menjalankan alur penuh kasir tunai: buka shift, pratinjau, bayar, struk, void, tutup', function () {
    $this->postJson('/api/v1/shifts', ['opening_cash' => 200000])
        ->assertCreated()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.summary.expected_cash', 200000);

    $cart = ['items' => [
        ['product_id' => $this->beras->id, 'quantity' => 2],
        ['product_id' => $this->gula->id, 'quantity' => 3],
    ], 'discount' => ['type' => 'percent', 'value' => 5]];

    $this->postJson('/api/v1/sales/preview', $cart)
        ->assertOk()
        ->assertJsonPath('data.subtotal', 193000)
        ->assertJsonPath('data.discount.amount', 9650)
        ->assertJsonPath('data.total', 183350)
        ->assertJsonPath('data.items.0.discount_amount', 7250)
        ->assertJsonPath('data.items.1.total', 45600)
        ->assertJsonPath('data.max_discount_without_authorization', 19300)
        ->assertJsonPath('data.requires_authorization', false);

    $sale = postSale([...$cart, 'payments' => [['method' => 'cash', 'amount' => 183350, 'cash_received' => 200000]]])
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.number', 'TRX-20261210-0001')
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.total', 183350)
        ->assertJsonPath('data.payments.0.change_amount', 16650)
        ->assertJsonPath('data.cashier.id', $this->kasir->id)
        ->json('data');

    expect($this->beras->fresh()?->stock_on_hand)->toBe(8)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(17)
        ->and(StockMovement::query()->where('type', 'sale_out')->where('reference_type', 'sale')->sum('quantity'))->toEqual(-5);

    $this->getJson("/api/v1/sales/{$sale['id']}/receipt")
        ->assertOk()
        ->assertJsonPath('data.store.cooperative_name', config('koperasi.store.cooperative_name'))
        ->assertJsonPath('data.number', 'TRX-20261210-0001')
        ->assertJsonPath('data.cashier_name', $this->kasir->name)
        ->assertJsonPath('data.items.0.name', 'Beras 5 kg')
        ->assertJsonPath('data.items.0.quantity', 2)
        ->assertJsonPath('data.discount_amount', 9650)
        ->assertJsonPath('data.cash_received', 200000)
        ->assertJsonPath('data.change_amount', 16650);

    $second = postSale(cashSalePayload([[$this->gula, 1]], 16000, 20000))
        ->assertJsonPath('data.number', 'TRX-20261210-0002')
        ->json('data');

    reverseSale(Sale::findOrFail($second['id']), 'void', [
        'reason' => 'Pembeli batal membeli',
        'supervisor' => ['username' => 'pengurus', 'password' => 'password'],
    ])->assertOk()
        ->assertJsonPath('data.status', 'voided')
        ->assertJsonPath('data.reversal.type', 'void')
        ->assertJsonPath('data.reversal.cash_refunded', 16000)
        ->assertJsonPath('data.reversal.authorized_by.id', $this->admin->id);

    expect($this->gula->fresh()?->stock_on_hand)->toBe(17);

    $this->postJson('/api/v1/held-carts', ['items' => [['product_id' => $this->beras->id, 'quantity' => 1]]])->assertCreated();

    $shift = $this->getJson('/api/v1/shifts/current')
        ->assertJsonPath('data.summary.sales_count', 1)
        ->assertJsonPath('data.summary.voided_count', 1)
        ->assertJsonPath('data.summary.voided_total', 16000)
        ->assertJsonPath('data.summary.payments.cash', 183350)
        ->assertJsonPath('data.summary.expected_cash', 383350)
        ->json('data');

    $this->postJson("/api/v1/shifts/{$shift['id']}/close", ['counted_cash' => 382350, 'note' => 'Kurang seribu'])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.expected_cash', 383350)
        ->assertJsonPath('data.counted_cash', 382350)
        ->assertJsonPath('data.cash_difference', -1000)
        ->assertJsonPath('data.closed_by.id', $this->kasir->id);

    expect(HeldCart::query()->count())->toBe(0);
    $this->getJson('/api/v1/shifts/current')->assertExactJson(['data' => null]);
    $this->artisan('stock:check')->assertSuccessful();
});

it('menolak penjualan tanpa shift terbuka', function () {
    postSale(cashSalePayload([[$this->gula, 1]], 16000))
        ->assertConflict()
        ->assertJsonPath('code', 'SHIFT_NOT_OPEN');

    expect(Sale::query()->count())->toBe(0);
});

it('mengabaikan harga dan total dari klien serta menolak pembayaran yang tidak cocok', function () {
    openShiftFor($this->kasir);

    postSale(cashSalePayload([[$this->gula, 2]], 1000, 1000))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PAYMENT_TOTAL_MISMATCH');

    postSale(cashSalePayload([[$this->gula, 2]], 32000, 30000))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payments.0.cash_received']);

    $payload = cashSalePayload([[$this->gula, 2]], 32000, 50000, ['total' => 1, 'subtotal' => 1]);
    $payload['items'][0]['unit_price'] = 1;

    postSale($payload)
        ->assertCreated()
        ->assertJsonPath('data.items.0.unit_price', 16000)
        ->assertJsonPath('data.total', 32000)
        ->assertJsonPath('data.payments.0.change_amount', 18000);

    expect(Sale::query()->count())->toBe(1);
});

it('memvalidasi penjualan', function (Closure $payload, string $field) {
    openShiftFor($this->kasir);
    $nonaktif = productWithStock(5, ['is_active' => false]);

    postSale($payload($nonaktif))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'tanpa item' => [fn () => cashSalePayload([], 1000), 'items'],
    'produk nonaktif' => [fn ($nonaktif) => cashSalePayload([[$nonaktif, 1]], 1000), 'items.0.product_id'],
    'produk ganda' => [fn () => cashSalePayload([[test()->gula, 1], [test()->gula, 1]], 32000), 'items.1.product_id'],
    'jumlah nol' => [fn () => cashSalePayload([[test()->gula, 0]], 1000), 'items.0.quantity'],
    'metode tidak dikenal' => [fn () => [...cashSalePayload([[test()->gula, 1]], 16000), 'payments' => [['method' => 'transfer', 'amount' => 16000]]], 'payments.0.method'],
    'persen di atas 100' => [fn () => cashSalePayload([[test()->gula, 1]], 16000, null, ['discount' => ['type' => 'percent', 'value' => 101]]), 'discount.value'],
    'tanpa pembayaran' => [fn () => ['items' => [['product_id' => test()->gula->id, 'quantity' => 1]]], 'payments'],
]);

it('menolak stok yang tidak cukup tanpa menyimpan apa pun', function () {
    openShiftFor($this->kasir);

    postSale(cashSalePayload([[$this->gula, 2], [$this->beras, 11]], 829500))
        ->assertConflict()
        ->assertJsonPath('code', 'STOCK_INSUFFICIENT');

    expect(Sale::query()->count())->toBe(0)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20);

    postSale(cashSalePayload([[$this->gula, 1]], 16000))->assertJsonPath('data.number', 'TRX-20261210-0001');
});

it('membulatkan diskon ke bawah dan membagi sisanya ke baris dengan pecahan terbesar', function () {
    openShiftFor($this->kasir);
    $a = productWithStock(5, ['selling_price' => 10000]);
    $b = productWithStock(5, ['selling_price' => 10000]);
    $c = productWithStock(5, ['selling_price' => 10000]);

    $this->postJson('/api/v1/sales/preview', [
        'items' => [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1], ['product_id' => $c->id, 'quantity' => 1]],
        'discount' => ['type' => 'amount', 'value' => 10],
    ])->assertJsonPath('data.items.*.discount_amount', [4, 3, 3])
        ->assertJsonPath('data.total', 29990);

    $d = productWithStock(5, ['selling_price' => 3333]);

    $this->postJson('/api/v1/sales/preview', [
        'items' => [['product_id' => $d->id, 'quantity' => 1]],
        'discount' => ['type' => 'percent', 'value' => 5],
    ])->assertJsonPath('data.discount.amount', 166)
        ->assertJsonPath('data.total', 3167);

    $this->postJson('/api/v1/sales/preview', [
        'items' => [['product_id' => $d->id, 'quantity' => 1]],
        'discount' => ['type' => 'amount', 'value' => 3334],
    ])->assertUnprocessable()->assertJsonValidationErrors(['discount.value']);
});

it('meminta otorisasi admin untuk diskon di atas batas', function () {
    openShiftFor($this->kasir);
    $payload = cashSalePayload([[$this->gula, 1]], 14000, null, ['discount' => ['type' => 'amount', 'value' => 2000]]);

    $this->postJson('/api/v1/sales/preview', $payload)->assertJsonPath('data.requires_authorization', true);

    postSale($payload)->assertForbidden()->assertJsonPath('code', 'SUPERVISOR_AUTH_FAILED');

    postSale([...$payload, 'supervisor' => ['username' => 'pengurus', 'password' => 'salah']])
        ->assertForbidden()
        ->assertJsonPath('code', 'SUPERVISOR_AUTH_FAILED');

    $kasirLain = userWithRole(Role::Kasir, ['username' => 'kasir2']);
    postSale([...$payload, 'supervisor' => ['username' => $kasirLain->username, 'password' => 'password']])
        ->assertForbidden();

    expect(AuditLog::query()->where('action', 'supervisor.auth_failed')->count())->toBe(2)
        ->and(Sale::query()->count())->toBe(0);

    $sale = postSale([...$payload, 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertCreated()
        ->assertJsonPath('data.discount.amount', 2000)
        ->assertJsonPath('data.discount.authorized_by.id', $this->admin->id)
        ->json('data');

    $log = AuditLog::query()->where('action', 'sale.discount_authorized')->sole();
    expect($log->auditable_id)->toBe($sale['id'])
        ->and($log->new_values['authorized_by'] ?? null)->toBe($this->admin->id)
        ->and($log->user_id)->toBe($this->kasir->id);

    // Diskon tepat di batas (10%) tidak butuh otorisasi.
    postSale(cashSalePayload([[$this->gula, 1]], 14400, null, ['discount' => ['type' => 'percent', 'value' => 10]]))
        ->assertCreated()
        ->assertJsonPath('data.discount.authorized_by', null);
});

it('admin yang berjualan tidak perlu mengirim otorisasi', function () {
    $this->actingAs($this->admin);
    openShiftFor($this->admin);

    postSale(cashSalePayload([[$this->gula, 1]], 8000, null, ['discount' => ['type' => 'percent', 'value' => 50]]))
        ->assertCreated()
        ->assertJsonPath('data.discount.authorized_by.id', $this->admin->id);
});

it('membatasi percobaan otorisasi admin yang gagal', function () {
    openShiftFor($this->kasir);
    $payload = cashSalePayload([[$this->gula, 1]], 8000, null, [
        'discount' => ['type' => 'percent', 'value' => 50],
        'supervisor' => ['username' => 'pengurus', 'password' => 'salah'],
    ]);

    foreach (range(1, 5) as $ignored) {
        postSale($payload)->assertForbidden();
    }

    postSale([...$payload, 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});

it('mengembalikan penjualan yang sama untuk Idempotency-Key yang diulang', function () {
    openShiftFor($this->kasir);
    $payload = cashSalePayload([[$this->gula, 2]], 32000, 50000);

    $first = postSale($payload, 'kunci-transaksi-1')->assertCreated()->json('data');

    postSale($payload, 'kunci-transaksi-1')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('data.id', $first['id'])
        ->assertJsonPath('data.number', $first['number']);

    postSale(cashSalePayload([[$this->gula, 3]], 48000), 'kunci-transaksi-1')
        ->assertUnprocessable()
        ->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');

    expect(Sale::query()->count())->toBe(1)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(18);

    $this->withHeaders(['Idempotency-Key' => ''])->postJson('/api/v1/sales', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['Idempotency-Key']);
});

it('menyimpan snapshot harga sehingga struk lama tidak berubah', function () {
    openShiftFor($this->kasir);
    $sale = postSale(cashSalePayload([[$this->gula, 1]], 16000))->json('data');

    $this->gula->update(['name' => 'Gula Pasir Premium', 'selling_price' => 18000, 'purchase_price' => 15000]);

    $this->getJson("/api/v1/sales/{$sale['id']}")
        ->assertJsonPath('data.items.0.name', 'Gula 1 kg')
        ->assertJsonPath('data.items.0.unit_price', 16000)
        ->assertJsonPath('data.total', 16000);

    expect(Sale::findOrFail($sale['id'])->items->first()?->unit_cost)->toBe(14000);
});

it('menampilkan dan memfilter daftar penjualan', function () {
    openShiftFor($this->kasir);
    postSale(cashSalePayload([[$this->gula, 1]], 16000));
    $this->travelTo('2026-12-10 18:00:00'); // 01:00 WIB tanggal 11
    postSale(cashSalePayload([[$this->beras, 1]], 72500))->assertJsonPath('data.number', 'TRX-20261211-0001');

    $this->getJson('/api/v1/sales?from=2026-12-11&to=2026-12-11')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.number', 'TRX-20261211-0001');

    $this->getJson('/api/v1/sales?q=TRX-20261210')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/sales?sort=total')->assertJsonPath('data.0.total', 16000);
});

it('menolak anggota mengakses kasir', function () {
    $this->actingAs(userWithRole(Role::Anggota));
    $sale = Sale::query()->first();

    $this->getJson('/api/v1/sales')->assertForbidden();
    $this->postJson('/api/v1/sales/preview', ['items' => [['product_id' => $this->gula->id, 'quantity' => 1]]])->assertForbidden();
    postSale(cashSalePayload([[$this->gula, 1]], 16000))->assertForbidden();
    $this->postJson('/api/v1/shifts', ['opening_cash' => 0])->assertForbidden();
    $this->getJson('/api/v1/shifts/current')->assertForbidden();
    $this->getJson('/api/v1/held-carts')->assertForbidden();
    expect($sale)->toBeNull();
});
