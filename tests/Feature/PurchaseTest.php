<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin);
    $this->actingAs($this->admin);
    $this->supplier = Supplier::factory()->create();
    $this->beras = Product::factory()->create(['name' => 'Beras', 'purchase_price' => 60000, 'selling_price' => 72500]);
    $this->gula = Product::factory()->create(['name' => 'Gula', 'purchase_price' => 14000, 'selling_price' => 16000]);
});

function purchasePayload(array $overrides = []): array
{
    return [
        'supplier_id' => test()->supplier->id,
        'invoice_number' => 'INV-001',
        'purchased_on' => '2026-12-09',
        'items' => [
            ['product_id' => test()->beras->id, 'quantity' => 10, 'unit_cost' => 62000],
            ['product_id' => test()->gula->id, 'quantity' => 25, 'unit_cost' => 14000],
        ],
        ...$overrides,
    ];
}

it('mencatat pembelian, menambah stok, dan menghitung total di server', function () {
    $this->travelTo('2026-12-10 03:00:00');

    $this->postJson('/api/v1/purchases', [...purchasePayload(), 'total_amount' => 1, 'items' => [
        ['product_id' => $this->beras->id, 'quantity' => 10, 'unit_cost' => 62000, 'subtotal' => 5],
        ['product_id' => $this->gula->id, 'quantity' => 25, 'unit_cost' => 14000],
    ]])->assertCreated()
        ->assertJsonPath('data.number', 'PB-20261210-0001')
        ->assertJsonPath('data.total_amount', 970000)
        ->assertJsonPath('data.items.0.subtotal', 620000)
        ->assertJsonPath('data.items.1.product.stock_on_hand', 25)
        ->assertJsonPath('data.supplier.id', $this->supplier->id)
        ->assertJsonPath('data.created_by.id', $this->admin->id)
        ->assertJsonPath('data.is_voided', false);

    $this->postJson('/api/v1/purchases', purchasePayload(['invoice_number' => 'INV-002']))
        ->assertJsonPath('data.number', 'PB-20261210-0002');

    expect($this->beras->fresh()?->stock_on_hand)->toBe(20)
        ->and(StockMovement::query()->where('type', 'purchase_in')->count())->toBe(4);
});

it('memakai tanggal toko (WIB) untuk nomor dan batas tanggal pembelian', function () {
    // 18:00 UTC = 01:00 WIB tanggal 11.
    $this->travelTo('2026-12-10 18:00:00');

    $this->postJson('/api/v1/purchases', purchasePayload(['purchased_on' => '2026-12-11']))
        ->assertCreated()
        ->assertJsonPath('data.number', 'PB-20261211-0001');

    $this->postJson('/api/v1/purchases', purchasePayload(['purchased_on' => '2026-12-12', 'invoice_number' => 'INV-009']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['purchased_on']);
});

it('memperbarui harga beli produk ke harga terakhir dan mencatat audit', function () {
    $this->postJson('/api/v1/purchases', purchasePayload())->assertCreated();

    expect($this->beras->fresh()?->purchase_price)->toBe(62000)
        ->and($this->gula->fresh()?->purchase_price)->toBe(14000);

    $logs = AuditLog::query()->where('action', 'product.price_changed')->get();
    expect($logs)->toHaveCount(1)
        ->and($logs[0]->auditable_id)->toBe($this->beras->id)
        ->and($logs[0]->old_values)->toEqual(['purchase_price' => 60000, 'selling_price' => 72500])
        ->and($logs[0]->new_values)->toEqual(['purchase_price' => 62000, 'selling_price' => 72500]);
});

it('memvalidasi pembelian', function (Closure $payload, string $field) {
    Supplier::factory()->create(['name' => 'Nonaktif', 'is_active' => false]);
    Product::factory()->create(['sku' => 'MATI-01', 'is_active' => false]);
    $this->postJson('/api/v1/purchases', purchasePayload(['invoice_number' => 'SUDAH-ADA']))->assertCreated();

    $this->postJson('/api/v1/purchases', purchasePayload($payload()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'supplier nonaktif' => [fn () => ['supplier_id' => Supplier::query()->where('name', 'Nonaktif')->value('id')], 'supplier_id'],
    'faktur ganda untuk supplier sama' => [fn () => ['invoice_number' => 'SUDAH-ADA'], 'invoice_number'],
    'tanpa item' => [fn () => ['items' => []], 'items'],
    'produk ganda' => [fn () => ['items' => [
        ['product_id' => test()->beras->id, 'quantity' => 1, 'unit_cost' => 1000],
        ['product_id' => test()->beras->id, 'quantity' => 2, 'unit_cost' => 1000],
    ]], 'items.0.product_id'],
    'produk nonaktif' => [fn () => ['items' => [
        ['product_id' => Product::query()->where('sku', 'MATI-01')->value('id'), 'quantity' => 1, 'unit_cost' => 1000],
    ]], 'items.0.product_id'],
    'jumlah nol' => [fn () => ['items' => [['product_id' => test()->beras->id, 'quantity' => 0, 'unit_cost' => 1000]]], 'items.0.quantity'],
    'harga desimal' => [fn () => ['items' => [['product_id' => test()->beras->id, 'quantity' => 1, 'unit_cost' => 1000.5]]], 'items.0.unit_cost'],
    'harga nol' => [fn () => ['items' => [['product_id' => test()->beras->id, 'quantity' => 1, 'unit_cost' => 0]]], 'items.0.unit_cost'],
]);

it('mengizinkan nomor faktur sama untuk supplier berbeda', function () {
    $this->postJson('/api/v1/purchases', purchasePayload())->assertCreated();
    $other = Supplier::factory()->create();

    $this->postJson('/api/v1/purchases', purchasePayload(['supplier_id' => $other->id]))->assertCreated();
});

it('void membalik stok dan tidak dapat diulang', function () {
    $id = $this->postJson('/api/v1/purchases', purchasePayload())->json('data.id');

    $this->postJson("/api/v1/purchases/{$id}/void", ['reason' => 'Salah input supplier'])
        ->assertOk()
        ->assertJsonPath('data.is_voided', true)
        ->assertJsonPath('data.void_reason', 'Salah input supplier')
        ->assertJsonPath('data.voided_by.id', $this->admin->id);

    expect($this->beras->fresh()?->stock_on_hand)->toBe(0)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(0)
        ->and(StockMovement::query()->where('type', 'purchase_void')->pluck('quantity')->sort()->values()->all())->toBe([-25, -10])
        ->and(AuditLog::query()->where('action', 'purchase.voided')->count())->toBe(1);

    $this->postJson("/api/v1/purchases/{$id}/void", ['reason' => 'Coba lagi'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'PURCHASE_ALREADY_VOIDED');
});

it('menolak void bila stok sudah terpakai, tanpa efek samping', function () {
    $id = $this->postJson('/api/v1/purchases', purchasePayload())->json('data.id');
    $this->postJson("/api/v1/products/{$this->gula->id}/stock-adjustments", ['quantity' => -5, 'reason' => 'damaged', 'note' => 'Basah'])
        ->assertCreated();

    $this->postJson("/api/v1/purchases/{$id}/void", ['reason' => 'Salah input'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'STOCK_INSUFFICIENT');

    expect($this->beras->fresh()?->stock_on_hand)->toBe(10)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20)
        ->and(StockMovement::query()->where('type', 'purchase_void')->count())->toBe(0);
    $this->getJson("/api/v1/purchases/{$id}")->assertJsonPath('data.is_voided', false);
});

it('menyaring daftar pembelian', function () {
    $this->postJson('/api/v1/purchases', purchasePayload(['purchased_on' => '2026-12-01']))->assertCreated();
    $voided = $this->postJson('/api/v1/purchases', purchasePayload(['invoice_number' => 'INV-777', 'purchased_on' => '2026-12-05']))->json('data.id');
    $this->postJson("/api/v1/purchases/{$voided}/void", ['reason' => 'Batal kirim']);

    $this->getJson('/api/v1/purchases')->assertJsonCount(2, 'data')->assertJsonPath('data.0.invoice_number', 'INV-777');
    $this->getJson('/api/v1/purchases?q=INV-7')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/purchases?status=active')->assertJsonCount(1, 'data')->assertJsonPath('data.0.invoice_number', 'INV-001');
    $this->getJson('/api/v1/purchases?from=2026-12-02&to=2026-12-31')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/purchases?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
});

it('kasir tidak dapat mencatat atau melihat pembelian', function () {
    $this->actingAs(userWithRole(Role::Kasir));

    $this->getJson('/api/v1/purchases')->assertForbidden();
    $this->postJson('/api/v1/purchases', purchasePayload())->assertForbidden();
});
