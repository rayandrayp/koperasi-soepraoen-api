<?php

namespace App\Imports;

use App\Enums\StockMovementType;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Services\ProductService;
use App\Services\StockLedger;
use App\Validation\ProductRules;
use Illuminate\Support\Facades\Validator;

/**
 * Impor produk baru. Kolom: sku, nama, kategori, satuan, barcode (pisahkan beberapa dengan "|"),
 * harga_beli, harga_jual, stok_awal (opsional), stok_minimum (opsional).
 * Kategori/satuan yang belum ada dibuat saat commit. SKU yang sudah terdaftar ditolak.
 */
class ProductImporter implements Importer
{
    public function __construct(
        private readonly ProductService $products,
        private readonly StockLedger $stock,
    ) {}

    public function requiredColumns(): array
    {
        return ['sku', 'nama', 'kategori', 'satuan', 'harga_beli', 'harga_jual'];
    }

    public function validate(array $rows): array
    {
        $inputs = array_map($this->normalize(...), $rows);

        $skus = array_map(fn (array $input) => mb_strtolower((string) $input['sku']), $inputs);
        $skuCounts = array_count_values(array_filter($skus));
        $barcodeCounts = array_count_values(array_merge(...array_map(fn (array $input) => $input['barcode'], $inputs)));

        $existingSkus = Product::query()->whereIn('sku', array_keys($skuCounts))->pluck('sku')
            ->map(fn (string $sku) => mb_strtolower($sku))->flip();
        $existingBarcodes = ProductBarcode::query()->whereIn('barcode', array_keys($barcodeCounts))->pluck('barcode')->flip();
        $inactiveCategories = $this->inactiveNames(Category::class, array_column($inputs, 'kategori'));
        $inactiveUnits = $this->inactiveNames(Unit::class, array_column($inputs, 'satuan'));

        $results = [];

        foreach ($inputs as $input) {
            $validator = Validator::make($input, [
                'sku' => ['required', ...ProductRules::SKU],
                'nama' => ['required', ...ProductRules::NAME],
                'kategori' => ['required', 'string', 'max:100'],
                'satuan' => ['required', 'string', 'max:50'],
                'harga_beli' => ['required', ...ProductRules::PURCHASE_PRICE],
                'harga_jual' => ['required', ...ProductRules::SELLING_PRICE],
                'stok_awal' => ProductRules::OPENING_STOCK,
                'stok_minimum' => ProductRules::MIN_STOCK,
                'barcode' => ['array', 'max:10'],
                'barcode.*' => ProductRules::BARCODE,
            ]);

            $errors = $validator->errors()->all();
            $sku = mb_strtolower((string) $input['sku']);

            if ($sku !== '' && ($skuCounts[$sku] ?? 0) > 1) {
                $errors[] = "SKU {$input['sku']} muncul lebih dari sekali di berkas.";
            }
            if ($existingSkus->has($sku)) {
                $errors[] = "SKU {$input['sku']} sudah terdaftar.";
            }
            foreach ($input['barcode'] as $barcode) {
                if ($barcodeCounts[$barcode] > 1) {
                    $errors[] = "Barcode {$barcode} muncul lebih dari sekali di berkas.";
                }
                if ($existingBarcodes->has($barcode)) {
                    $errors[] = "Barcode {$barcode} sudah dipakai produk lain.";
                }
            }
            if (isset($inactiveCategories[mb_strtolower((string) $input['kategori'])])) {
                $errors[] = "Kategori {$input['kategori']} nonaktif.";
            }
            if (isset($inactiveUnits[mb_strtolower((string) $input['satuan'])])) {
                $errors[] = "Satuan {$input['satuan']} nonaktif.";
            }

            $results[] = $errors === []
                ? ['data' => $input, 'errors' => []]
                : ['data' => null, 'errors' => array_values(array_unique($errors))];
        }

        return $results;
    }

    public function commit(array $rows, ImportBatch $batch): void
    {
        foreach ($rows as $row) {
            /** @var array{sku: string, nama: string, kategori: string, satuan: string, harga_beli: int, harga_jual: int, stok_awal: int, stok_minimum: int, barcode: list<string>} $data */
            $data = $row->data;

            $product = $this->products->create([
                'sku' => $data['sku'],
                'name' => $data['nama'],
                'category_id' => Category::query()->firstOrCreate(['name' => $data['kategori']])->id,
                'unit_id' => Unit::query()->firstOrCreate(['name' => $data['satuan']])->id,
                'purchase_price' => $data['harga_beli'],
                'selling_price' => $data['harga_jual'],
                'min_stock' => $data['stok_minimum'],
            ], $data['barcode']);

            if ($data['stok_awal'] > 0) {
                $this->stock->record($product, StockMovementType::OpeningStock, $data['stok_awal'], $batch, 'Stok awal dari impor produk');
            }

            $row->update(['result_id' => $product->id]);
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array{sku: string, nama: string, kategori: string, satuan: string, harga_beli: int|string, harga_jual: int|string, stok_awal: int|string, stok_minimum: int|string, barcode: list<string>}
     */
    private function normalize(array $row): array
    {
        $barcodes = array_values(array_filter(array_map('trim', explode('|', $row['barcode'] ?? '')), fn ($b) => $b !== ''));

        return [
            'sku' => trim($row['sku'] ?? ''),
            'nama' => trim($row['nama'] ?? ''),
            'kategori' => trim($row['kategori'] ?? ''),
            'satuan' => trim($row['satuan'] ?? ''),
            'harga_beli' => CsvValue::rupiah($row['harga_beli'] ?? ''),
            'harga_jual' => CsvValue::rupiah($row['harga_jual'] ?? ''),
            'stok_awal' => CsvValue::integer($row['stok_awal'] ?? ''),
            'stok_minimum' => CsvValue::integer($row['stok_minimum'] ?? ''),
            'barcode' => $barcodes,
        ];
    }

    /**
     * @param  class-string<Category|Unit>  $model
     * @param  list<string>  $names
     * @return array<string, bool>
     */
    private function inactiveNames(string $model, array $names): array
    {
        return $model::query()->whereIn('name', array_unique($names))->where('is_active', false)->pluck('name')
            ->mapWithKeys(fn (string $name) => [mb_strtolower($name) => true])->all();
    }
}
