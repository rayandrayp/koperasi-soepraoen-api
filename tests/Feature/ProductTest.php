<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->category = Category::factory()->create(['name' => 'Sembako']);
    $this->unit = Unit::factory()->create(['name' => 'Pcs']);
});

function productPayload(array $overrides = []): array
{
    return [
        'sku' => 'BRS-001',
        'name' => 'Beras Premium 5 kg',
        'category_id' => test()->category->id,
        'unit_id' => test()->unit->id,
        'purchase_price' => 68000,
        'selling_price' => 72500,
        'min_stock' => 10,
        'is_online' => true,
        'barcodes' => ['8991234567890', '12345678'],
        ...$overrides,
    ];
}

it('admin menambah produk dengan beberapa barcode', function () {
    $this->actingAs(userWithRole(Role::Admin));

    $this->postJson('/api/v1/products', productPayload())
        ->assertCreated()
        ->assertJsonPath('data.sku', 'BRS-001')
        ->assertJsonPath('data.selling_price', 72500)
        ->assertJsonPath('data.stock_on_hand', 0)
        ->assertJsonPath('data.category.name', 'Sembako')
        ->assertJsonPath('data.unit.name', 'Pcs')
        ->assertJsonPath('data.barcodes', ['8991234567890', '12345678'])
        ->assertJsonPath('data.is_active', true);
});

it('memvalidasi produk', function (array $override, string $field) {
    $this->actingAs(userWithRole(Role::Admin));
    Product::factory()->withBarcode('11112222')->create(['sku' => 'ADA-001']);

    $this->postJson('/api/v1/products', productPayload($override))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'harga jual di bawah Rp 100' => [['selling_price' => 99], 'selling_price'],
    'harga desimal' => [['selling_price' => 1500.5], 'selling_price'],
    'SKU sudah ada' => [['sku' => 'ADA-001'], 'sku'],
    'barcode bukan angka' => [['barcodes' => ['ABC12345']], 'barcodes.0'],
    'barcode terlalu pendek' => [['barcodes' => ['1234567']], 'barcodes.0'],
    'barcode terlalu panjang' => [['barcodes' => ['12345678901234']], 'barcodes.0'],
    'barcode dipakai produk lain' => [['barcodes' => ['11112222']], 'barcodes.0'],
    'barcode ganda di permintaan' => [['barcodes' => ['87654321', '87654321']], 'barcodes.0'],
]);

it('mencatat perubahan harga di audit log, tidak untuk perubahan lain', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $product = Product::factory()->create(['purchase_price' => 10000, 'selling_price' => 12000]);

    $this->patchJson("/api/v1/products/{$product->id}", ['name' => 'Nama Baru'])->assertOk();
    expect(AuditLog::query()->where('action', 'product.price_changed')->count())->toBe(0);

    $this->patchJson("/api/v1/products/{$product->id}", ['selling_price' => 13500])
        ->assertOk()
        ->assertJsonPath('data.selling_price', 13500);

    $log = AuditLog::query()->where('action', 'product.price_changed')->sole();
    expect($log->old_values)->toEqual(['purchase_price' => 10000, 'selling_price' => 12000])
        ->and($log->new_values)->toEqual(['purchase_price' => 10000, 'selling_price' => 13500]);
});

it('mengizinkan SKU sendiri saat mengubah produk', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $product = Product::factory()->create(['sku' => 'SAMA-1']);

    $this->patchJson("/api/v1/products/{$product->id}", ['sku' => 'SAMA-1', 'is_active' => false])
        ->assertOk()
        ->assertJsonPath('data.is_active', false);
});

it('kasir dapat membaca dan mencari barcode, tetapi tidak dapat mengubah', function () {
    $product = Product::factory()->withBarcode('8990001112223')->create();
    $this->actingAs(userWithRole(Role::Kasir));

    $this->getJson('/api/v1/products')->assertOk();
    $this->getJson('/api/v1/products/lookup?barcode=8990001112223')
        ->assertOk()
        ->assertJsonPath('data.id', $product->id);
    $this->postJson('/api/v1/products', productPayload())->assertForbidden();
    $this->patchJson("/api/v1/products/{$product->id}", ['selling_price' => 5000])->assertForbidden();
    $this->postJson("/api/v1/products/{$product->id}/barcodes", ['barcode' => '99998888'])->assertForbidden();
});

it('anggota tidak dapat mengakses endpoint produk staf', function () {
    $this->actingAs(userWithRole(Role::Anggota));

    $this->getJson('/api/v1/products')->assertForbidden();
});

it('mengembalikan NOT_FOUND untuk barcode tidak dikenal', function () {
    $this->actingAs(userWithRole(Role::Kasir));

    $this->getJson('/api/v1/products/lookup?barcode=00000000')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('mencari berdasarkan nama sebagian, awalan SKU, dan barcode tepat', function () {
    $this->actingAs(userWithRole(Role::Kasir));
    Product::factory()->create(['name' => 'Minyak Goreng 1 L', 'sku' => 'MYK-01']);
    Product::factory()->withBarcode('8997776665554')->create(['name' => 'Gula Pasir 1 kg', 'sku' => 'GLA-01']);
    Product::factory()->create(['name' => 'Teh Celup', 'sku' => 'TEH-01']);

    $this->getJson('/api/v1/products?q=goreng')->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', 'MYK-01');
    $this->getJson('/api/v1/products?q=GLA')->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', 'GLA-01');
    $this->getJson('/api/v1/products?q=8997776665554')->assertJsonCount(1, 'data')->assertJsonPath('data.0.sku', 'GLA-01');
});

it('menambah dan menghapus barcode dengan audit log', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $product = Product::factory()->withBarcode('11223344')->create();

    $this->postJson("/api/v1/products/{$product->id}/barcodes", ['barcode' => '55667788'])
        ->assertOk()
        ->assertJsonPath('data.barcodes', ['11223344', '55667788']);

    $this->deleteJson("/api/v1/products/{$product->id}/barcodes/11223344")
        ->assertOk()
        ->assertJsonPath('data.barcodes', ['55667788']);

    $this->deleteJson("/api/v1/products/{$product->id}/barcodes/00000000")->assertNotFound();

    expect(AuditLog::query()->whereIn('action', ['product.barcode_added', 'product.barcode_removed'])->count())->toBe(2);
});

it('mengunggah, mengganti, dan menghapus foto produk', function () {
    Storage::fake('public');
    $this->actingAs(userWithRole(Role::Admin));
    $product = Product::factory()->create();

    $first = $this->post("/api/v1/products/{$product->id}/photo", ['photo' => UploadedFile::fake()->image('a.jpg')], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.photo_url');
    $firstPath = $product->fresh()?->photo_path;
    expect($first)->toBeString();
    Storage::disk('public')->assertExists((string) $firstPath);

    $this->post("/api/v1/products/{$product->id}/photo", ['photo' => UploadedFile::fake()->image('b.png')], ['Accept' => 'application/json'])->assertOk();
    Storage::disk('public')->assertMissing((string) $firstPath);

    $this->post("/api/v1/products/{$product->id}/photo", ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable();

    $this->deleteJson("/api/v1/products/{$product->id}/photo")->assertOk()->assertJsonPath('data.photo_url', null);
});

it('mencari produk di bawah 200 ms pada 10 ribu produk', function () {
    $this->actingAs(userWithRole(Role::Kasir));
    $now = now();

    foreach (array_chunk(range(1, 10000), 1000) as $chunk) {
        DB::table('products')->insert(array_map(fn (int $i) => [
            'sku' => sprintf('SKU-%05d', $i),
            'name' => "Produk Uji {$i}",
            'category_id' => $this->category->id,
            'unit_id' => $this->unit->id,
            'purchase_price' => 1000,
            'selling_price' => 1500,
            'created_at' => $now,
            'updated_at' => $now,
        ], $chunk));
        DB::table('product_barcodes')->insert(array_map(fn (int $i) => [
            'product_id' => DB::table('products')->where('sku', sprintf('SKU-%05d', $i))->value('id'),
            'barcode' => sprintf('899%010d', $i),
        ], array_slice($chunk, 0, 50)));
    }

    $this->getJson('/api/v1/products?q=Uji 9999')->assertOk();

    $timings = [];
    foreach (['/api/v1/products?q=Uji 9999', '/api/v1/products?q=SKU-0999', '/api/v1/products/lookup?barcode=8990000000042'] as $url) {
        $start = hrtime(true);
        $this->getJson($url)->assertOk();
        $timings[$url] = (hrtime(true) - $start) / 1e6;
    }

    expect(max($timings))->toBeLessThan(200.0);
});
