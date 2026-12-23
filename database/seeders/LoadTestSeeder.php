<?php

namespace Database\Seeders;

use App\Enums\DisbursementMethod;
use App\Enums\OrderPaymentMethod;
use App\Enums\PaymentMethod;
use App\Enums\PosBillType;
use App\Enums\Role;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Member;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\CashShiftService;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use App\Services\MemberService;
use App\Services\OrderService;
use App\Services\PosBillService;
use App\Services\SaleService;
use App\Services\SavingsLedger;
use App\Services\StockLedger;
use App\Services\WalletLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Data uji beban (docs/UJI-BEBAN.md): 1.200 anggota bersaldo dan ber-PIN, 2 kasir, 502 produk, dan riwayat 90 hari.
 * Saldo, stok, dan transaksi dibuat lewat layanan resmi agar rekonsiliasi cocok. Hanya berjalan di database uji beban;
 * dijalankan oleh `scripts/load/uji.ps1 siapkan`.
 */
class LoadTestSeeder extends Seeder
{
    public const DATABASE = 'koperasi_load';

    public const PORT = 3317;

    public const PIN = '246810';

    /** Produk rebutan skenario D: stok tepat 100, tidak pernah terjual di riwayat. */
    public const CONTESTED_SKU = 'LT-REBUT';

    public const CONTESTED_STOCK = 100;

    /** Produk skenario E; saldo 20 anggota terakhir hanya cukup untuk satu buah. */
    public const WALLET_SKU = 'LT-SALDO';

    private const MEMBERS = 1200;

    private const SINGLE_ORDER_MEMBERS = 20;

    private const PRODUCTS = 500;

    private const DAYS = 90;

    private const SALES_PER_DAY = 100;

    private const ORDERS = 1500;

    public static function assertLoadDatabase(): void
    {
        $connection = config('database.connections.'.config('database.default'));

        if (app()->environment() !== 'load'
            || ($connection['database'] ?? null) !== self::DATABASE
            || ($connection['host'] ?? null) !== '127.0.0.1'
            || (int) ($connection['port'] ?? 0) !== self::PORT
            || config('koperasi.payments.gateway') !== 'fake') {
            throw new RuntimeException('Hanya boleh berjalan di lingkungan uji beban: APP_ENV=load, database '.self::DATABASE.' di 127.0.0.1:'.self::PORT.', PAYMENT_GATEWAY=fake.');
        }
    }

    public static function memberNumber(int $i): string
    {
        return (string) (31000001 + $i);
    }

    public function run(MemberService $members, WalletLedger $wallets, SavingsLedger $savings, StockLedger $stock): void
    {
        self::assertLoadDatabase();

        if (Product::query()->exists()) {
            throw new RuntimeException('Database uji beban sudah berisi; jalankan migrate:fresh lebih dulu.');
        }

        $this->call(DatabaseSeeder::class);

        $start = Carbon::now('UTC')->startOfDay()->subDays(self::DAYS);
        try {
            Carbon::setTestNow($start->copy()->subDay());
            $products = DB::transaction(fn () => $this->seedProducts($stock));
            $cashiers = $this->seedCashiers();
            $created = DB::transaction(fn () => $this->seedMembers($members, $wallets, $savings));
            $this->seedHistory($start, $products, $cashiers, $created);
        } finally {
            Carbon::setTestNow();
        }

        // PIN dibuat berbiaya rendah selama riwayat dibuat; server harus menanggung biaya hash yang sebenarnya.
        DB::table('wallets')->update(['pin_hash' => Hash::make(self::PIN)]);
        User::query()->where('username', config('koperasi.admin_awal.username'))->update(['must_change_password' => false]);
    }

    /**
     * @return Collection<int, Product>
     */
    private function seedProducts(StockLedger $stock): Collection
    {
        $categories = collect(['Sembako', 'Makanan', 'Minuman', 'Kebutuhan Rumah', 'Alat Tulis', 'Perawatan'])
            ->map(fn (string $name) => Category::query()->create(['name' => $name, 'is_active' => true])->id);
        $unit = Unit::query()->create(['name' => 'Buah', 'abbreviation' => 'bh', 'is_active' => true])->id;

        $make = function (string $sku, string $name, int $price, int $opening, int $i) use ($stock, $categories, $unit): Product {
            $product = Product::create([
                'sku' => $sku,
                'name' => $name,
                'category_id' => $categories[$i % $categories->count()],
                'unit_id' => $unit,
                'purchase_price' => intdiv($price * 8, 10),
                'selling_price' => $price,
                'min_stock' => 10,
                'is_active' => true,
                'is_online' => true,
                'is_favorite' => $i < 12,
            ]);
            $product->barcodes()->create(['barcode' => sprintf('899%010d', $i + 1)]);
            $stock->record($product, StockMovementType::OpeningStock, $opening, reason: 'Data uji beban');

            return $product;
        };

        $kinds = ['Beras', 'Minyak', 'Gula', 'Kopi', 'Teh', 'Sabun', 'Mi Instan', 'Biskuit', 'Susu', 'Buku'];
        $products = collect(range(0, self::PRODUCTS - 1))->map(
            fn (int $i) => $make(sprintf('LT-%04d', $i + 1), "{$kinds[$i % 10]} Uji ".($i + 1), 1000 * ($i % 20 + 1), 5000, $i),
        );
        $make(self::CONTESTED_SKU, 'Produk Rebutan', 5000, self::CONTESTED_STOCK, self::PRODUCTS);
        $make(self::WALLET_SKU, 'Produk Uji Saldo', 40000, 1000, self::PRODUCTS + 1);

        return $products;
    }

    /**
     * @return list<User>
     */
    private function seedCashiers(): array
    {
        return array_map(function (int $n) {
            $user = User::query()->create([
                'username' => "kasir.beban{$n}",
                'name' => "Kasir Beban {$n}",
                'password' => (string) config('koperasi.demo_password'),
                'is_active' => true,
                'must_change_password' => false,
            ]);
            $user->assignRole(Role::Kasir->value);

            return $user;
        }, [1, 2]);
    }

    /**
     * @return list<Member>
     */
    private function seedMembers(MemberService $members, WalletLedger $wallets, SavingsLedger $savings): array
    {
        $workUnit = WorkUnit::query()->firstOrCreate(['name' => 'Staf Umum'], ['is_active' => true])->id;
        $cheapPin = Hash::make(self::PIN, ['rounds' => 4]);

        $created = [];
        for ($i = 0; $i < self::MEMBERS; $i++) {
            $member = $members->create([
                'member_number' => self::memberNumber($i),
                'name' => 'Anggota Beban '.($i + 1),
                'work_unit_id' => $workUnit,
                'joined_at' => now()->subYear()->toDateString(),
                'salary_deduction_amount' => 100000,
            ], withPassword: false, recordPrincipal: true)['member'];

            $wallet = $member->wallet()->firstOrFail();
            $wallet->forceFill(['pin_hash' => $cheapPin, 'pin_set_at' => now()])->save();
            $wallets->record($wallet, WalletTransactionType::OpeningBalance, $i < self::MEMBERS - self::SINGLE_ORDER_MEMBERS ? 2000000 : 50000, description: 'Data uji beban');
            $savings->record($member->savingsAccount()->firstOrFail(), SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 50000 * ($i % 24 + 1), null, 'Data uji beban');

            $created[] = $member->refresh();
        }

        // Satu hash untuk semua akun: biaya pemeriksaannya saat login tetap sama dengan hash yang berbeda-beda.
        DB::table('users')->whereIn('id', array_map(fn (Member $m) => $m->user_id, $created))
            ->update(['password' => Hash::make((string) config('koperasi.demo_password')), 'must_change_password' => false]);

        return $created;
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  list<User>  $cashiers
     * @param  list<Member>  $members
     */
    private function seedHistory(Carbon $start, Collection $products, array $cashiers, array $members): void
    {
        $shifts = app(CashShiftService::class);
        $loans = app(LoanService::class);
        $calculator = app(LoanCalculator::class);
        $admin = User::query()->where('username', config('koperasi.admin_awal.username'))->firstOrFail();
        $buyers = array_slice($members, 0, self::MEMBERS - self::SINGLE_ORDER_MEMBERS);
        $ordersPerDay = (int) ceil(self::ORDERS / self::DAYS);

        for ($day = 0; $day < self::DAYS; $day++) {
            DB::transaction(function () use ($day, $start, $products, $cashiers, $members, $buyers, $ordersPerDay, $shifts, $loans, $calculator, $admin) {
                $now = $start->copy()->addDays($day)->addHours(2);
                Carbon::setTestNow($now);
                $open = array_map(fn (User $cashier) => $shifts->open($cashier, 200000), $cashiers);

                for ($n = 0; $n < self::SALES_PER_DAY; $n++) {
                    Carbon::setTestNow($now->addMinutes(4));
                    $buyer = $n % 5 === 0 ? $buyers[($day * self::SALES_PER_DAY + $n) % count($buyers)] : null;
                    $this->sell($cashiers[$n % 2], $products->random(mt_rand(1, 4)), $buyer, "riwayat-{$day}-{$n}");
                }

                for ($n = 0; $n < $ordersPerDay; $n++) {
                    $i = $day * $ordersPerDay + $n;
                    $this->order($members[$i % count($members)], $products->random(1)->firstOrFail(), $i, $cashiers[0]);
                }

                if ($day < 50) {
                    foreach (range(0, 3) as $n) {
                        $member = $buyers[$day * 4 + $n];
                        [$loan] = $loans->apply($member, $calculator->minAmount(), $calculator->tenors()[0], 'Data uji beban', "riwayat-pinjaman-{$member->id}");
                        $loans->approve($loan, DisbursementMethod::Transfer, 'UJI', $admin);
                    }
                }

                foreach ($open as $i => $shift) {
                    /** @var CashShift $shift */
                    $shifts->close($shift, $shifts->summarize($shift)['expected_cash'], null, $cashiers[$i]);
                }
            });

            if ($day % 10 === 9) {
                $this->command?->info('Riwayat '.($day + 1).' hari selesai.');
            }
        }
    }

    /**
     * Penjualan kasir: tunai, atau dengan saldo lewat QR tagihan bila ada anggota.
     *
     * @param  Collection<int, Product>  $products
     */
    private function sell(User $cashier, Collection $products, ?Member $buyer, string $key): void
    {
        $items = array_values($products->map(fn (Product $p) => ['product_id' => $p->id, 'quantity' => 1])->all());
        $total = (int) $products->sum('selling_price');
        $bill = null;
        if ($buyer !== null) {
            $bills = app(PosBillService::class);
            $bill = $bills->authorize($bills->create($cashier, $total, type: PosBillType::Wallet), $buyer->refresh(), self::PIN, null);
        }

        app(SaleService::class)->create($cashier, $items, null, null, [[
            'method' => $buyer === null ? PaymentMethod::Cash : PaymentMethod::Wallet,
            'amount' => $total,
            'cash_received' => $buyer === null ? $total : null,
            'pay_token_id' => null,
            'pos_bill_id' => $bill?->id,
            'qris_payment_id' => null,
        ]], null, $key, hash('sha256', $key));
    }

    /**
     * Pesanan "bayar di toko" kedaluwarsa dibiarkan apa adanya; sebagian besar pesanan lain dibayar saldo dan selesai.
     */
    private function order(Member $member, Product $product, int $i, User $cashier): void
    {
        $orders = app(OrderService::class);
        $method = $i % 5 === 0 || $member->wallet()->firstOrFail()->balance < 100000 ? OrderPaymentMethod::PayAtStore : OrderPaymentMethod::Wallet;
        [$order] = $orders->checkout($member->refresh(), [['product_id' => $product->id, 'quantity' => 1]], $method, $method === OrderPaymentMethod::Wallet ? self::PIN : null, "riwayat-{$i}", hash('sha256', "riwayat-{$i}"));

        if ($method === OrderPaymentMethod::Wallet) {
            $i % 10 === 1
                ? $orders->cancel($order, $member->user()->firstOrFail(), 'Batal (uji beban)')
                : $orders->complete($order, $order->pickup_code, $cashier);
        }
    }
}
