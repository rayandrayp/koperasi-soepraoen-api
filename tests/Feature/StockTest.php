<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->admin = userWithRole(Role::Admin);
    $this->actingAs($this->admin);
    $this->product = Product::factory()->create(['min_stock' => 5]);
});

function adjust(int $productId, int $quantity, string $reason = 'correction', string $note = 'Koreksi hitung')
{
    return test()->postJson("/api/v1/products/{$productId}/stock-adjustments", compact('quantity', 'reason', 'note'));
}

it('menyesuaikan stok dengan alasan dan mencatat audit', function () {
    adjust($this->product->id, 12, 'correction', 'Barang ditemukan di gudang')
        ->assertCreated()
        ->assertJsonPath('data.type', 'adjustment')
        ->assertJsonPath('data.quantity', 12)
        ->assertJsonPath('data.stock_after', 12)
        ->assertJsonPath('data.reason', 'Koreksi: Barang ditemukan di gudang')
        ->assertJsonPath('data.reference.type', 'stock_adjustment')
        ->assertJsonPath('data.user.id', $this->admin->id);

    adjust($this->product->id, -2, 'damaged', 'Kemasan sobek')->assertJsonPath('data.stock_after', 10);

    $log = AuditLog::query()->where('action', 'stock.adjusted')->latest('id')->firstOrFail();
    expect($log->old_values)->toEqual(['stock_on_hand' => 12])
        ->and($log->new_values)->toEqual(['stock_on_hand' => 10, 'quantity' => -2, 'reason' => 'damaged', 'note' => 'Kemasan sobek']);
});

it('menolak penyesuaian yang membuat stok negatif', function () {
    adjust($this->product->id, 3)->assertCreated();

    adjust($this->product->id, -4)->assertStatus(409)->assertJsonPath('code', 'STOCK_INSUFFICIENT');

    expect($this->product->fresh()?->stock_on_hand)->toBe(3)
        ->and(DB::table('stock_adjustments')->count())->toBe(1);
});

it('memvalidasi penyesuaian', function (array $payload, string $field) {
    $this->postJson("/api/v1/products/{$this->product->id}/stock-adjustments", [
        'quantity' => 1, 'reason' => 'other', 'note' => 'Catatan', ...$payload,
    ])->assertUnprocessable()->assertJsonValidationErrors([$field]);
})->with([
    'jumlah nol' => [['quantity' => 0], 'quantity'],
    'jumlah desimal' => [['quantity' => 1.5], 'quantity'],
    'alasan tidak dikenal' => [['reason' => 'dicuri'], 'reason'],
    'tanpa keterangan' => [['note' => ''], 'note'],
]);

it('menampilkan kartu stok dengan referensi dokumen dan filter', function () {
    $supplier = Supplier::factory()->create();
    $this->travelTo('2026-12-09 02:00:00');
    $this->postJson('/api/v1/purchases', [
        'supplier_id' => $supplier->id,
        'purchased_on' => '2026-12-09',
        'items' => [['product_id' => $this->product->id, 'quantity' => 20, 'unit_cost' => 5000]],
    ])->assertCreated();

    $this->travelTo('2026-12-10 02:00:00');
    adjust($this->product->id, -3, 'expired', 'Lewat tanggal');

    $this->getJson("/api/v1/products/{$this->product->id}/stock-movements")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.type', 'adjustment')
        ->assertJsonPath('data.0.stock_after', 17)
        ->assertJsonPath('data.1.type', 'purchase_in')
        ->assertJsonPath('data.1.reference.type', 'purchase')
        ->assertJsonPath('data.1.reference.number', 'PB-20261209-0001');

    $this->getJson("/api/v1/products/{$this->product->id}/stock-movements?type=purchase_in")->assertJsonCount(1, 'data');
    $this->getJson("/api/v1/products/{$this->product->id}/stock-movements?from=2026-12-10&to=2026-12-10")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'adjustment');
});

it('menandai dan menyaring produk dengan stok menipis', function () {
    $habis = Product::factory()->create(['name' => 'Habis', 'min_stock' => 5]);
    $aman = Product::factory()->create(['name' => 'Aman', 'min_stock' => 5]);
    $tanpaMinimum = Product::factory()->create(['name' => 'Tanpa minimum', 'min_stock' => 0]);
    adjust($aman->id, 6);
    adjust($this->product->id, 5);

    $names = collect($this->getJson('/api/v1/products?low_stock=1&per_page=100')->assertOk()->json('data'))->pluck('name');
    expect($names->all())->toContain('Habis', $this->product->name)
        ->not->toContain('Aman', 'Tanpa minimum');

    $this->getJson("/api/v1/products/{$habis->id}")
        ->assertJsonPath('data.is_low_stock', true)
        ->assertJsonPath('data.stock_available', 0);
    $this->getJson("/api/v1/products/{$tanpaMinimum->id}")->assertJsonPath('data.is_low_stock', false);
});

it('stok setiap produk sama dengan jumlah mutasinya setelah rangkaian operasi', function () {
    $supplier = Supplier::factory()->create();
    $products = Product::factory()->count(3)->create();
    [$a, $b, $c] = $products->all();

    $first = $this->postJson('/api/v1/purchases', [
        'supplier_id' => $supplier->id,
        'purchased_on' => now()->toDateString(),
        'items' => [
            ['product_id' => $a->id, 'quantity' => 30, 'unit_cost' => 1000],
            ['product_id' => $b->id, 'quantity' => 10, 'unit_cost' => 2000],
        ],
    ])->json('data.id');
    $this->postJson('/api/v1/purchases', [
        'supplier_id' => $supplier->id,
        'purchased_on' => now()->toDateString(),
        'items' => [['product_id' => $c->id, 'quantity' => 7, 'unit_cost' => 3000]],
    ])->assertCreated();
    adjust($a->id, -4);
    adjust($b->id, 2);
    $this->postJson("/api/v1/purchases/{$first}/void", ['reason' => 'Retur ke supplier'])->assertStatus(409);
    adjust($a->id, -26);
    $this->postJson("/api/v1/purchases/{$first}/void", ['reason' => 'Retur ke supplier'])->assertStatus(409);
    adjust($a->id, 30);
    $this->postJson("/api/v1/purchases/{$first}/void", ['reason' => 'Retur ke supplier'])->assertOk();

    $stocktake = $this->postJson('/api/v1/stocktakes')->json('data.id');
    $this->putJson("/api/v1/stocktakes/{$stocktake}/items", ['items' => [
        ['product_id' => $b->id, 'counted_quantity' => 0],
        ['product_id' => $c->id, 'counted_quantity' => 9],
    ]])->assertOk();
    $this->postJson("/api/v1/stocktakes/{$stocktake}/confirm")->assertOk();

    foreach ([$a, $b, $c] as $product) {
        $fresh = $product->fresh();
        $movements = StockMovement::query()->where('product_id', $product->id)->orderBy('id')->get();
        expect($fresh?->stock_on_hand)->toBe((int) $movements->sum('quantity'))
            ->and($fresh?->stock_on_hand)->toBe($movements->last()?->stock_after);
    }

    expect([$a->fresh()?->stock_on_hand, $b->fresh()?->stock_on_hand, $c->fresh()?->stock_on_hand])->toBe([0, 0, 9]);
    $this->artisan('stock:check')->assertSuccessful();
});

it('stock:check melaporkan cache stok yang tidak cocok dengan mutasi', function () {
    adjust($this->product->id, 5);
    DB::table('products')->where('id', $this->product->id)->update(['stock_on_hand' => 7]);

    $this->artisan('stock:check')
        ->expectsOutputToContain('1 produk tidak cocok')
        ->assertFailed();
});

it('mutasi stok tidak dapat diubah atau dihapus', function () {
    adjust($this->product->id, 5);
    $movement = StockMovement::query()->firstOrFail();

    expect(fn () => $movement->update(['quantity' => 50]))->toThrow(LogicException::class)
        ->and(fn () => $movement->delete())->toThrow(LogicException::class);
});

it('kasir tidak dapat melihat kartu stok atau menyesuaikan stok', function () {
    $this->actingAs(userWithRole(Role::Kasir));

    $this->getJson("/api/v1/products/{$this->product->id}/stock-movements")->assertForbidden();
    adjust($this->product->id, 5)->assertForbidden();
});
