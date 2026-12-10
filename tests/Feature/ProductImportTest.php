<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\UploadedFile;

beforeEach(function () {
    $this->actingAs(userWithRole(Role::Admin));
    Product::factory()->withBarcode('77778888')->create(['sku' => 'LAMA-01']);
});

function csvFile(string $content, string $name = 'produk.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function uploadProducts(string $csv): ImportBatch
{
    $id = test()->post('/api/v1/imports/products', ['file' => csvFile($csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

const PRODUCT_HEADER = "sku,nama,kategori,satuan,barcode,harga_beli,harga_jual,stok_awal,stok_minimum\n";

it('membuat pratinjau dan mendeteksi setiap jenis baris bermasalah', function () {
    $batch = uploadProducts(PRODUCT_HEADER.implode("\n", [
        'BRS-01,Beras 5 kg,Sembako,Karung,8991111111111|12345678,68000,72500,20,5',
        'BRS-01,Beras ganda,Sembako,Karung,,68000,72500,0,0',
        'LAMA-01,SKU sudah ada,Sembako,Pcs,,1000,1500,0,0',
        'GLA-01,Gula,Sembako,Kg,ABC,12000,14000,0,0',
        'GLA-02,Gula murah,Sembako,Kg,,12000,99,0,0',
        'GLA-03,,Sembako,Kg,,12000,14000,0,0',
        'GLA-04,Gula stok,Sembako,Kg,,12000,14000,-3,0',
        'GLA-05,Gula barcode lama,Sembako,Kg,77778888,12000,14000,0,0',
        'GLA-06,Gula A,Sembako,Kg,55556666,12000,14000,0,0',
        'GLA-07,Gula B,Sembako,Kg,55556666,12000,14000,0,0',
    ]));

    expect($batch->total_rows)->toBe(10)
        ->and($batch->valid_rows)->toBe(0)
        ->and($batch->invalid_rows)->toBe(10);

    $errors = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?per_page=100")->assertOk()->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['row_number'] => implode(' | ', $row['errors'])]);

    expect($errors[2])->toContain('SKU BRS-01 muncul lebih dari sekali')
        ->and($errors[4])->toContain('SKU LAMA-01 sudah terdaftar')
        ->and($errors[5])->toContain('Barcode harus 8–13 digit angka')
        ->and($errors[6])->toContain('Harga jual minimal 100')
        ->and($errors[7])->toContain('Nama wajib diisi')
        ->and($errors[8])->toContain('Stok awal minimal 0')
        ->and($errors[9])->toContain('Barcode 77778888 sudah dipakai produk lain')
        ->and($errors[10])->toContain('Barcode 55556666 muncul lebih dari sekali');
});

it('commit hanya memproses baris valid, membuat kategori/satuan baru, barcode, dan stok awal', function () {
    $batch = uploadProducts(PRODUCT_HEADER.implode("\n", [
        'BRS-01,Beras 5 kg,Sembako,Karung,8991111111111|12345678,68000,72500,20,5',
        'TEH-01,Teh Celup,Minuman,Kotak,,4000,5500,,',
        'RUSAK,,Minuman,Kotak,,4000,5500,0,0',
    ]));
    expect($batch->valid_rows)->toBe(2);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")
        ->assertOk()
        ->assertJsonPath('data.status', 'committed');

    $beras = Product::query()->where('sku', 'BRS-01')->with('barcodes', 'category')->sole();
    expect($beras->stock_on_hand)->toBe(20)
        ->and($beras->min_stock)->toBe(5)
        ->and($beras->category->name)->toBe('Sembako')
        ->and($beras->barcodes->pluck('barcode')->sort()->values()->all())->toBe(['12345678', '8991111111111']);

    $movement = StockMovement::query()->where('product_id', $beras->id)->sole();
    expect($movement->type->value)->toBe('opening_stock')
        ->and($movement->quantity)->toBe(20)
        ->and($movement->stock_after)->toBe(20)
        ->and($movement->reference_id)->toBe($batch->id);

    expect(Product::query()->where('sku', 'TEH-01')->sole()->stock_on_hand)->toBe(0)
        ->and(StockMovement::query()->count())->toBe(1)
        ->and(Category::query()->where('name', 'Minuman')->exists())->toBeTrue()
        ->and(Product::query()->where('sku', 'RUSAK')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('action', 'import.committed')->sole()->new_values)
        ->toMatchArray(['committed_rows' => 2, 'skipped_rows' => 1]);

    $this->getJson("/api/v1/imports/{$batch->id}/rows?is_valid=1")->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.result_id', $beras->id);
});

it('tidak menyimpan apa pun sebelum commit', function () {
    uploadProducts(PRODUCT_HEADER.'BRS-01,Beras 5 kg,Sembako,Karung,,68000,72500,20,5');

    expect(Product::query()->where('sku', 'BRS-01')->exists())->toBeFalse();
});

it('menolak commit kedua dan commit setelah dibatalkan', function () {
    $batch = uploadProducts(PRODUCT_HEADER.'BRS-01,Beras 5 kg,Sembako,Karung,,68000,72500,20,5');
    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();

    $this->postJson("/api/v1/imports/{$batch->id}/commit")
        ->assertStatus(409)
        ->assertJsonPath('code', 'IMPORT_ALREADY_COMMITTED');
    expect(Product::query()->where('sku', 'BRS-01')->count())->toBe(1)
        ->and((int) StockMovement::query()->sum('quantity'))->toBe(20);

    $second = uploadProducts(PRODUCT_HEADER.'BRS-02,Beras 10 kg,Sembako,Karung,,130000,140000,0,0');
    $this->postJson("/api/v1/imports/{$second->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/imports/{$second->id}/commit")->assertStatus(409)->assertJsonPath('code', 'IMPORT_CANCELLED');
    expect(Product::query()->where('sku', 'BRS-02')->exists())->toBeFalse();
});

it('menolak commit bila data berubah sejak pratinjau', function () {
    $batch = uploadProducts(PRODUCT_HEADER."BRS-01,Beras 5 kg,Sembako,Karung,,68000,72500,20,5\nBRS-02,Beras 10 kg,Sembako,Karung,,130000,140000,0,0");
    Product::factory()->create(['sku' => 'BRS-02']);

    $this->postJson("/api/v1/imports/{$batch->id}/commit")
        ->assertStatus(409)
        ->assertJsonPath('code', 'IMPORT_STALE');

    expect(Product::query()->where('sku', 'BRS-01')->exists())->toBeFalse()
        ->and($batch->fresh()?->status->value)->toBe('draft');
});

it('menolak commit tanpa baris valid', function () {
    $batch = uploadProducts(PRODUCT_HEADER.'LAMA-01,Duplikat,Sembako,Pcs,,1000,1500,0,0');

    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertUnprocessable()->assertJsonPath('code', 'IMPORT_EMPTY');
});

it('menerima CSV Excel: titik koma, BOM, dan format rupiah', function () {
    $batch = uploadProducts("\xEF\xBB\xBFSKU;Nama;Kategori;Satuan;Harga Beli;Harga Jual\nMYK-01;Minyak Goreng 1 L;Sembako;Botol;Rp 15.000;17.500\n\n");

    expect($batch->valid_rows)->toBe(1);
    $this->postJson("/api/v1/imports/{$batch->id}/commit")->assertOk();

    expect(Product::query()->where('sku', 'MYK-01')->sole())
        ->purchase_price->toBe(15000)
        ->selling_price->toBe(17500);
});

it('menolak berkas tanpa kolom wajib atau tanpa data', function (string $csv, string $message) {
    $this->post('/api/v1/imports/products', ['file' => csvFile($csv)], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('errors.file.0', $message);
})->with([
    'kolom kurang' => ["sku,nama\nA,B", 'Kolom wajib tidak ada: kategori, satuan, harga_beli, harga_jual.'],
    'hanya judul' => [PRODUCT_HEADER, 'Berkas tidak berisi baris data.'],
]);

it('mengunduh baris bermasalah sebagai CSV', function () {
    $batch = uploadProducts(PRODUCT_HEADER."BRS-01,Beras 5 kg,Sembako,Karung,,68000,72500,20,5\nGLA-02,Gula murah,Sembako,Kg,,12000,99,0,0");

    $csv = $this->get("/api/v1/imports/{$batch->id}/invalid-rows.csv")
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->getContent();

    expect($csv)->toContain('baris,sku,nama')
        ->toContain('3,GLA-02,"Gula murah"')
        ->toContain('Harga jual minimal 100')
        ->not->toContain('BRS-01');
});

it('hanya admin yang dapat mengimpor', function () {
    $this->actingAs(userWithRole(Role::Kasir));

    $this->post('/api/v1/imports/products', ['file' => csvFile(PRODUCT_HEADER.'A,B,C,D,,1,100,0,0')], ['Accept' => 'application/json'])
        ->assertForbidden();
    $this->getJson('/api/v1/imports')->assertForbidden();
});
