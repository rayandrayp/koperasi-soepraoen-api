<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockMovement;

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Admin));
    $this->a = Product::factory()->create();
    $this->b = Product::factory()->create();
    $this->c = Product::factory()->create();

    foreach ([[$this->a, 10], [$this->b, 20], [$this->c, 5]] as [$product, $quantity]) {
        $this->postJson("/api/v1/products/{$product->id}/stock-adjustments", ['quantity' => $quantity, 'reason' => 'correction', 'note' => 'Stok awal'])
            ->assertCreated();
    }
});

function startStocktake(): int
{
    return test()->postJson('/api/v1/stocktakes', ['notes' => 'Opname akhir bulan'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->json('data.id');
}

function countItems(int $id, array $items)
{
    return test()->putJson("/api/v1/stocktakes/{$id}/items", ['items' => $items]);
}

it('menampilkan selisih sebelum konfirmasi lalu menerapkannya', function () {
    $this->travelTo('2026-12-10 04:00:00');
    $id = startStocktake();

    countItems($id, [
        ['product_id' => $this->a->id, 'counted_quantity' => 8],
        ['product_id' => $this->b->id, 'counted_quantity' => 23],
        ['product_id' => $this->c->id, 'counted_quantity' => 5],
    ])->assertOk()
        ->assertJsonPath('data.number', 'OPN-20261210-0001')
        ->assertJsonPath('data.counted_products', 3)
        ->assertJsonPath('data.products_with_difference', 2);

    $this->getJson("/api/v1/stocktakes/{$id}/items?has_difference=1&sort=difference")
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.product.id', $this->a->id)
        ->assertJsonPath('data.0.system_quantity', 10)
        ->assertJsonPath('data.0.difference', -2)
        ->assertJsonPath('data.1.difference', 3);

    expect(StockMovement::query()->where('type', 'stocktake')->count())->toBe(0);

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    expect([$this->a->fresh()?->stock_on_hand, $this->b->fresh()?->stock_on_hand, $this->c->fresh()?->stock_on_hand])->toBe([8, 23, 5])
        ->and(StockMovement::query()->where('type', 'stocktake')->count())->toBe(2)
        ->and(StockMovement::query()->where('type', 'stocktake')->value('reason'))->toBe('Opname OPN-20261210-0001');

    $log = AuditLog::query()->where('action', 'stocktake.confirmed')->sole();
    expect($log->new_values)->toMatchArray(['counted_products' => 3, 'adjusted_products' => 2, 'quantity_added' => 3, 'quantity_removed' => 2]);
});

it('tidak menghapus penjualan yang terjadi setelah barang dihitung', function () {
    $id = startStocktake();
    countItems($id, [['product_id' => $this->a->id, 'counted_quantity' => 9]]);

    // Setelah dihitung, 4 barang keluar (mewakili penjualan di kasir).
    $this->postJson("/api/v1/products/{$this->a->id}/stock-adjustments", ['quantity' => -4, 'reason' => 'other', 'note' => 'Terjual'])
        ->assertCreated();

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertOk();

    // 10 − 4 terjual + (9 − 10) selisih opname = 5, bukan 9.
    expect($this->a->fresh()?->stock_on_hand)->toBe(5);
});

it('menghitung ulang menimpa hitungan lama, null menghapus produk', function () {
    $id = startStocktake();
    countItems($id, [
        ['product_id' => $this->a->id, 'counted_quantity' => 1],
        ['product_id' => $this->b->id, 'counted_quantity' => 2],
    ]);

    countItems($id, [
        ['product_id' => $this->a->id, 'counted_quantity' => 10],
        ['product_id' => $this->b->id, 'counted_quantity' => null],
    ])->assertJsonPath('data.counted_products', 1)->assertJsonPath('data.products_with_difference', 0);

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertOk();
    expect(StockMovement::query()->where('type', 'stocktake')->count())->toBe(0)
        ->and($this->b->fresh()?->stock_on_hand)->toBe(20);
});

it('menolak konfirmasi kedua, perubahan setelah selesai, dan konfirmasi setelah batal', function () {
    $id = startStocktake();
    countItems($id, [['product_id' => $this->a->id, 'counted_quantity' => 7]]);
    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertOk();

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertStatus(409)->assertJsonPath('code', 'STOCKTAKE_CLOSED');
    countItems($id, [['product_id' => $this->a->id, 'counted_quantity' => 1]])->assertStatus(409)->assertJsonPath('code', 'STOCKTAKE_CLOSED');
    $this->postJson("/api/v1/stocktakes/{$id}/cancel")->assertStatus(409);
    expect($this->a->fresh()?->stock_on_hand)->toBe(7);

    $second = startStocktake();
    countItems($second, [['product_id' => $this->a->id, 'counted_quantity' => 0]]);
    $this->postJson("/api/v1/stocktakes/{$second}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/stocktakes/{$second}/confirm")
        ->assertStatus(409)
        ->assertJsonPath('code', 'STOCKTAKE_CLOSED')
        ->assertJsonPath('message', 'Opname OPN-'.now('Asia/Jakarta')->format('Ymd').'-0002 sudah dibatalkan.');
    expect($this->a->fresh()?->stock_on_hand)->toBe(7);
});

it('menolak konfirmasi opname kosong', function () {
    $id = startStocktake();

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertUnprocessable()->assertJsonPath('code', 'STOCKTAKE_EMPTY');
});

it('membatalkan seluruh konfirmasi bila satu selisih membuat stok negatif', function () {
    $id = startStocktake();
    countItems($id, [
        ['product_id' => $this->a->id, 'counted_quantity' => 12],
        ['product_id' => $this->c->id, 'counted_quantity' => 0],
    ]);
    $this->postJson("/api/v1/products/{$this->c->id}/stock-adjustments", ['quantity' => -3, 'reason' => 'other', 'note' => 'Terjual'])
        ->assertCreated();

    $this->postJson("/api/v1/stocktakes/{$id}/confirm")->assertStatus(409)->assertJsonPath('code', 'STOCK_INSUFFICIENT');

    expect($this->a->fresh()?->stock_on_hand)->toBe(10)
        ->and($this->c->fresh()?->stock_on_hand)->toBe(2);
    $this->getJson("/api/v1/stocktakes/{$id}")->assertJsonPath('data.status', 'draft');
});

it('memvalidasi hitungan', function (array $items, string $field) {
    $id = startStocktake();

    countItems($id, $items)->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'hitungan negatif' => [[['product_id' => 1, 'counted_quantity' => -1]], 'items.0.counted_quantity'],
    'hitungan tidak dikirim' => [[['product_id' => 1]], 'items.0.counted_quantity'],
    'produk tidak ada' => [[['product_id' => 999999, 'counted_quantity' => 1]], 'items.0.product_id'],
]);

it('menyaring daftar opname dan membatasi akses ke admin', function () {
    startStocktake();
    $cancelled = startStocktake();
    $this->postJson("/api/v1/stocktakes/{$cancelled}/cancel");

    $this->getJson('/api/v1/stocktakes?status=draft')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/stocktakes')->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $cancelled);

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/stocktakes')->assertForbidden();
    $this->postJson('/api/v1/stocktakes')->assertForbidden();
});
