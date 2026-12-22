<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Models\Category;
use App\Models\Product;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\MemberService;
use App\Services\StockLedger;
use App\Services\WalletLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Data contoh untuk lokal/staging: master data, 12 produk berstok awal, 1 kasir, dan 10 anggota bersaldo awal.
 * Ditolak di production dan tidak dijalankan dua kali. Semua akun demo memakai password DEMO_PASSWORD.
 *
 *     php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    private const PRODUCTS = [
        // sku, nama, kategori, satuan, harga beli, harga jual, stok awal, stok minimum
        ['DM-001', 'Beras Premium 5 kg', 'Sembako', 'Karung', 68000, 75000, 40, 10],
        ['DM-002', 'Minyak Goreng 2 L', 'Sembako', 'Botol', 32000, 36000, 60, 12],
        ['DM-003', 'Gula Pasir 1 kg', 'Sembako', 'Bungkus', 15500, 17500, 80, 15],
        ['DM-004', 'Telur Ayam 1 kg', 'Sembako', 'Kilogram', 26000, 29000, 25, 10],
        ['DM-005', 'Mi Instan Goreng', 'Makanan', 'Bungkus', 2800, 3500, 200, 40],
        ['DM-006', 'Kopi Bubuk 200 g', 'Minuman', 'Bungkus', 11000, 13500, 30, 8],
        ['DM-007', 'Teh Celup isi 25', 'Minuman', 'Kotak', 5500, 7000, 45, 10],
        ['DM-008', 'Air Mineral 600 ml', 'Minuman', 'Botol', 2500, 3500, 120, 24],
        ['DM-009', 'Sabun Mandi Batang', 'Kebutuhan Rumah', 'Buah', 3200, 4000, 70, 15],
        ['DM-010', 'Deterjen Bubuk 800 g', 'Kebutuhan Rumah', 'Bungkus', 17000, 19500, 4, 8],
        ['DM-011', 'Pasta Gigi 190 g', 'Kebutuhan Rumah', 'Buah', 11500, 13500, 35, 8],
        ['DM-012', 'Buku Tulis 38 lbr', 'Alat Tulis', 'Buah', 3000, 4000, 0, 20],
    ];

    private const MEMBERS = [
        ['Agus Santoso', 'Staf Umum', 250000],
        ['Budi Prasetyo', 'Staf Umum', 150000],
        ['Citra Lestari', 'Keuangan', 400000],
        ['Dewi Anggraini', 'Keuangan', 0],
        ['Eko Wahyudi', 'Logistik', 75000],
        ['Fajar Nugroho', 'Logistik', 500000],
        ['Gita Permata', 'Kesehatan', 120000],
        ['Hadi Kurniawan', 'Kesehatan', 300000],
        ['Indah Sari', 'Staf Umum', 50000],
        ['Joko Susilo', 'Logistik', 200000],
    ];

    public function run(MemberService $members, StockLedger $stock, WalletLedger $wallets): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder tidak boleh dijalankan di production.');
        }

        if (Product::query()->where('sku', 'DM-001')->exists()) {
            $this->command?->warn('Data demo sudah ada; dilewati.');

            return;
        }

        $this->call([RoleSeeder::class, UsipaReferenceSeeder::class]);

        $password = (string) config('koperasi.demo_password');

        DB::transaction(function () use ($members, $stock, $wallets, $password) {
            foreach (self::PRODUCTS as [$sku, $name, $category, $unit, $purchase, $selling, $opening, $min]) {
                $product = Product::create([
                    'sku' => $sku,
                    'name' => $name,
                    'category_id' => Category::query()->firstOrCreate(['name' => $category], ['is_active' => true])->id,
                    'unit_id' => Unit::query()->firstOrCreate(['name' => $unit], ['abbreviation' => mb_substr($unit, 0, 3), 'is_active' => true])->id,
                    'purchase_price' => $purchase,
                    'selling_price' => $selling,
                    'min_stock' => $min,
                    'is_active' => true,
                    'is_online' => true,
                    'is_favorite' => $opening >= 100,
                ]);

                if ($opening > 0) {
                    $stock->record($product, StockMovementType::OpeningStock, $opening, reason: 'Data demo');
                }
            }

            $cashier = User::query()->firstOrCreate(
                ['username' => 'kasir.demo'],
                ['name' => 'Kasir Demo', 'password' => $password, 'is_active' => true, 'must_change_password' => false],
            );
            $cashier->assignRole(Role::Kasir->value);

            foreach (self::MEMBERS as $i => [$name, $workUnit, $balance]) {
                $member = $members->create([
                    'member_number' => (string) (21010001 + $i),
                    'name' => $name,
                    'work_unit_id' => WorkUnit::query()->firstOrCreate(['name' => $workUnit], ['is_active' => true])->id,
                    'rank_id' => Rank::query()->where('name', UsipaReferenceSeeder::RANKS[8 + $i])->value('id'),
                    'satker_id' => Satker::query()->where('name', UsipaReferenceSeeder::SATKERS[0])->value('id'),
                    'joined_at' => now()->subYear()->toDateString(),
                    'salary_deduction_amount' => 100000,
                ], withPassword: false)['member'];

                $member->user()->firstOrFail()->forceFill(['password' => $password, 'must_change_password' => false])->save();

                if ($balance > 0) {
                    $wallets->record($member->wallet()->firstOrFail(), WalletTransactionType::OpeningBalance, $balance, description: 'Data demo');
                }
            }
        });

        $this->command?->info('Data demo dibuat: 12 produk, kasir.demo, dan 10 anggota (username = NRP 21010001–21010010).');
    }
}
