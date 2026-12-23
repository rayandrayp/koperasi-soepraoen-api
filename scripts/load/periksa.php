<?php

/*
 * Pemeriksaan uji beban (docs/UJI-BEBAN.md), dijalankan oleh uji.ps1:
 *   php scripts/load/periksa.php lingkungan      tampilkan dan pastikan database uji beban
 *   php scripts/load/periksa.php cache-config    cache konfigurasi tanpa scramble.security_strategy, yang membuat
 *                                                `config:cache` gagal (docs/UJI-BEBAN.md, temuan 1)
 *   php scripts/load/periksa.php kueri           jumlah dan waktu query per endpoint (satu pengguna, tanpa beban)
 *   php scripts/load/periksa.php data <berkas>   periksa kebenaran data setelah skenario D–F
 */

use App\Models\User;
use Database\Seeders\LoadTestSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$db = config('database.connections.'.config('database.default'));
printf("APP_ENV=%s  DB=%s@%s:%s  PAYMENT_GATEWAY=%s\n", app()->environment(), $db['database'], $db['host'], $db['port'], config('koperasi.payments.gateway'));
LoadTestSeeder::assertLoadDatabase();

if (($argv[1] ?? '') === 'cache-config') {
    // Koneksi MySQL tetap per worker: di Windows koneksi baru per permintaan menghabiskan port lokal.
    config(['scramble.security_strategy' => null, 'database.connections.mysql.options' => [PDO::ATTR_PERSISTENT => true]]);
    file_put_contents(app()->getCachedConfigPath(), '<?php return '.var_export(config()->all(), true).';'.PHP_EOL);
    exit(0);
}

if (($argv[1] ?? '') === 'kueri') {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = [$query->sql, $query->time];
    });
    $member = User::query()->where('username', LoadTestSeeder::memberNumber(3))->firstOrFail();
    $cashier = User::query()->where('username', 'kasir.beban1')->firstOrFail();
    $admin = User::query()->where('username', 'admin')->firstOrFail();
    $orderId = DB::table('orders')->where('member_id', $member->member->id)->value('id');
    $paths = [
        [$member, '/me'], [$member, '/me/wallet'], [$member, '/catalog/products'], [$member, '/catalog/products?q=Kopi'], [$member, '/catalog/categories'],
        [$member, '/me/orders'], [$member, "/me/orders/{$orderId}"], [$member, '/me/savings'], [$member, '/me/loans'],
        [$cashier, '/shifts/current'], [$cashier, '/products/lookup?barcode=8990000000001'], [$admin, '/wallets/reconciliation'],
    ];
    foreach ([false, true] as $print) {
        foreach ($paths as [$user, $path]) {
            Auth::forgetGuards();
            Auth::guard('web')->setUser($user->fresh());
            $queries = [];
            $response = $app->make(HttpKernel::class)->handle(Request::create("/api/v1{$path}", server: ['HTTP_ACCEPT' => 'application/json']));
            if (! $print) {
                continue; // putaran pemanasan
            }
            printf("%-45s %d  %2d query  %6.1f ms\n", $path, $response->getStatusCode(), count($queries), array_sum(array_column($queries, 1)));
            foreach (array_count_values(array_column($queries, 0)) as $sql => $n) {
                if ($n > 1) {
                    printf("      %dx %s\n", $n, substr($sql, 0, 160));
                }
            }
            usort($queries, fn ($a, $b) => $b[1] <=> $a[1]);
            printf("      terlama %.1f ms: %s\n", $queries[0][1] ?? 0, substr($queries[0][0] ?? '', 0, 200));
        }
    }
    exit(0);
}

if (($argv[1] ?? '') !== 'data') {
    exit(0);
}

$count = fn (string $sql, array $bind = []) => (int) DB::selectOne("SELECT COUNT(*) AS n FROM ({$sql}) x", $bind)->n;
$reserved = "SELECT i.product_id, SUM(i.quantity) AS qty FROM order_items i JOIN orders o ON o.id = i.order_id
    WHERE o.status IN ('paid', 'preparing', 'ready_for_pickup') OR (o.status = 'pending_payment' AND (o.reservation_expires_at IS NULL OR o.reservation_expires_at > UTC_TIMESTAMP())) GROUP BY i.product_id";
$contested = DB::table('products')->where('sku', LoadTestSeeder::CONTESTED_SKU)->first();
$walletProduct = DB::table('products')->where('sku', LoadTestSeeder::WALLET_SKU)->value('id');

$ordered = (int) DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->where('product_id', $contested->id)->whereNotIn('status', ['cancelled', 'expired'])->sum('quantity');
$sold = (int) DB::table('sale_items')->where('product_id', $contested->id)->sum('quantity');
$singleOrders = DB::select('SELECT COUNT(*) AS n FROM orders o JOIN order_items i ON i.order_id = o.id WHERE i.product_id = ? GROUP BY o.member_id', [$walletProduct]);

$violations = [
    'stok fisik minus' => $count('SELECT id FROM products WHERE stock_on_hand < 0'),
    'stok tersedia minus' => $count("SELECT p.id FROM products p JOIN ({$reserved}) r ON r.product_id = p.id WHERE p.stock_on_hand < r.qty"),
    'stok berbeda dari jumlah mutasi' => $count('SELECT p.id FROM products p LEFT JOIN stock_movements m ON m.product_id = p.id GROUP BY p.id, p.stock_on_hand HAVING p.stock_on_hand <> COALESCE(SUM(m.quantity), 0)'),
    'saldo minus' => $count('SELECT id FROM wallets WHERE balance < 0'),
    'saldo berbeda dari jumlah mutasi' => $count('SELECT w.id FROM wallets w LEFT JOIN wallet_transactions t ON t.wallet_id = w.id GROUP BY w.id, w.balance HAVING w.balance <> COALESCE(SUM(t.amount), 0)'),
    'Idempotency-Key menghasilkan lebih dari satu pesanan' => $count('SELECT member_id FROM orders GROUP BY member_id, idempotency_key HAVING COUNT(*) > 1'),
    'Idempotency-Key menghasilkan lebih dari satu penjualan' => $count('SELECT cashier_id FROM sales WHERE idempotency_key IS NOT NULL GROUP BY cashier_id, idempotency_key HAVING COUNT(*) > 1'),
    'pesanan saldo tanpa tepat satu potongan' => $count("SELECT o.id FROM orders o LEFT JOIN wallet_transactions t ON t.reference_type = 'order' AND t.reference_id = o.id AND t.type = 'purchase' WHERE o.payment_method = 'wallet' GROUP BY o.id, o.total HAVING COUNT(t.id) <> 1 OR SUM(t.amount) <> -o.total"),
    'produk rebutan: terjual + dipesan melebihi stok awal' => max(0, $ordered + $sold - LoadTestSeeder::CONTESTED_STOCK),
    'anggota skenario E dengan lebih dari satu pesanan' => count(array_filter($singleOrders, fn ($r) => $r->n > 1)),
    'pesanan tanpa barang' => $count('SELECT o.id FROM orders o LEFT JOIN order_items i ON i.order_id = o.id WHERE i.id IS NULL'),
    'penjualan: pembayaran tidak sama dengan total' => $count('SELECT s.id FROM sales s LEFT JOIN sale_payments p ON p.sale_id = s.id WHERE s.order_id IS NULL GROUP BY s.id, s.total HAVING s.total <> COALESCE(SUM(p.amount), 0)'),
];
$info = [
    'rebutan_stok_fisik' => $contested->stock_on_hand,
    'rebutan_dipesan' => $ordered,
    'rebutan_terjual_kasir' => $sold,
    'skenario_e_anggota_dengan_pesanan' => count($singleOrders),
    'skenario_f_pesanan' => DB::table('orders')->where('idempotency_key', 'like', 'uji-f-%')->count(),
    'skenario_f_penjualan' => DB::table('sales')->where('idempotency_key', 'like', 'uji-f-%')->count(),
];

file_put_contents($argv[2], json_encode(['pelanggaran' => $violations, 'info' => $info], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
foreach ($violations as $name => $n) {
    printf("%s  %s: %d\n", $n === 0 ? 'OK   ' : 'SALAH', $name, $n);
}
print_r($info);
exit(array_sum($violations) === 0 ? 0 : 1);
