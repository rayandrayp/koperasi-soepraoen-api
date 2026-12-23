<?php

use App\Enums\Role;
use App\Enums\WalletTransactionType;
use App\Models\Sale;
use App\Services\WalletLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Data dihitung tangan (WIB = UTC+7):
 * - 10 Des 12.00 WIB: gula ×1 = 16.000, lalu di-void → tidak masuk penjualan bersih.
 * - 10 Des 23.30 WIB (16.30 UTC): gula ×2 = 32.000 tunai, HPP 2 × 10.000 → laba 12.000.
 * - 11 Des 00.30 WIB (17.30 UTC, masih 10 Des UTC): kopi ×4 = 10.000 tunai, HPP 4 × 2.000 → laba 2.000.
 * - 11 Des 09.00 WIB: kopi ×2 = 5.000 lewat saldo, HPP 4.000 → laba 1.000.
 */
beforeEach(function () {
    $this->travelTo('2026-12-01 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir, ['name' => 'Kasir Satu']);
    $this->gula = productWithStock(20, ['sku' => 'GULA-1', 'name' => 'Gula 1 kg', 'purchase_price' => 10000, 'selling_price' => 16000, 'min_stock' => 5]);
    $this->kopi = productWithStock(30, ['sku' => 'KOPI-1', 'name' => 'Kopi sachet', 'purchase_price' => 2000, 'selling_price' => 2500, 'min_stock' => 0]);
    $this->member = memberWithBalance(50000);

    $this->travelTo('2026-12-10 04:00:00');
    openShiftFor($this->kasir);
    $this->actingAs($this->kasir);

    $this->travelTo('2026-12-10 05:00:00');
    $voided = Sale::findOrFail(postSale(cashSalePayload([[$this->gula, 1]], 16000))->json('data.id'));
    reverseSale($voided, 'void', ['reason' => 'Batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])->assertOk();

    $this->travelTo('2026-12-10 16:30:00');
    postSale(cashSalePayload([[$this->gula, 2]], 32000))->assertCreated();

    $this->travelTo('2026-12-10 17:30:00');
    postSale(cashSalePayload([[$this->kopi, 4]], 10000))->assertCreated();

    $this->travelTo('2026-12-11 02:00:00');
    $code = $this->actingAs($this->member->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');
    $token = $this->actingAs($this->kasir)->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 5000])->assertOk()->json('data.id');
    postSale([
        'items' => [['product_id' => $this->kopi->id, 'quantity' => 2]],
        'payments' => [['method' => 'wallet', 'amount' => 5000, 'pay_token_id' => $token]],
    ])->assertCreated();

    $this->travelTo('2026-12-11 05:00:00');
});

function getReport(string $uri): TestResponse
{
    return test()->actingAs(test()->admin)->getJson('/api/v1/reports/'.$uri);
}

it('menghitung penjualan bersih per tanggal WIB dan memisahkan void', function () {
    getReport('sales?range=custom&from=2026-12-10&to=2026-12-10')
        ->assertOk()
        ->assertJsonPath('data.summary.transactions', 1)
        ->assertJsonPath('data.summary.total', 32000)
        ->assertJsonPath('data.summary.cost', 20000)
        ->assertJsonPath('data.summary.gross_profit', 12000)
        ->assertJsonPath('data.summary.voided', ['count' => 1, 'total' => 16000])
        ->assertJsonPath('data.summary.returned', ['count' => 0, 'total' => 0])
        ->assertJsonPath('data.by_day', [['date' => '2026-12-10', 'transactions' => 1, 'total' => 32000, 'gross_profit' => 12000]]);

    getReport('sales?range=custom&from=2026-12-10&to=2026-12-11')
        ->assertOk()
        ->assertJsonPath('data.summary.transactions', 3)
        ->assertJsonPath('data.summary.total', 47000)
        ->assertJsonPath('data.summary.gross_profit', 15000)
        ->assertJsonPath('data.by_day.1', ['date' => '2026-12-11', 'transactions' => 2, 'total' => 15000, 'gross_profit' => 3000])
        ->assertJsonPath('data.by_payment_method', [
            ['method' => 'cash', 'transactions' => 2, 'amount' => 42000],
            ['method' => 'qris', 'transactions' => 0, 'amount' => 0],
            ['method' => 'wallet', 'transactions' => 1, 'amount' => 5000],
            ['method' => 'credit', 'transactions' => 0, 'amount' => 0],
        ])
        ->assertJsonPath('data.by_channel.cashiers.0.cashier.name', 'Kasir Satu')
        ->assertJsonPath('data.by_channel.cashiers.0.transactions', 3)
        ->assertJsonPath('data.by_channel.online', ['transactions' => 0, 'total' => 0]);
});

it('memakai rentang hari ini menurut WIB secara default', function () {
    getReport('sales')->assertOk()
        ->assertJsonPath('data.range', ['from' => '2026-12-11', 'to' => '2026-12-11'])
        ->assertJsonPath('data.summary.total', 15000);

    getReport('sales?range=7d')->assertOk()
        ->assertJsonPath('data.range.from', '2026-12-05')
        ->assertJsonCount(7, 'data.by_day');
});

it('menolak rentang tidak valid atau lebih dari 366 hari', function () {
    getReport('sales?range=custom&from=2026-12-10')->assertUnprocessable()->assertJsonValidationErrors('to');
    getReport('sales?range=custom&from=2026-12-10&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    getReport('sales?range=custom&from=2025-01-01&to=2026-01-02')->assertUnprocessable()->assertJsonValidationErrors('to');
    getReport('sales?range=custom&from=2025-01-01&to=2026-01-01')->assertOk();
    getReport('sales?range=year')->assertUnprocessable()->assertJsonValidationErrors('range');
});

it('mengurutkan produk terlaris dengan omzet dan laba', function () {
    getReport('sales/products?range=custom&from=2026-12-10&to=2026-12-11')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0', [
            'product_id' => $this->kopi->id, 'sku' => 'KOPI-1', 'barcodes' => [], 'name' => 'Kopi sachet',
            'category' => $this->kopi->category->name, 'unit' => $this->kopi->unit->name,
            'quantity' => 6, 'transactions' => 2, 'revenue' => 15000, 'cost' => 12000, 'gross_profit' => 3000,
        ])
        ->assertJsonPath('data.1.quantity', 2)
        ->assertJsonPath('data.1.gross_profit', 12000);
});

it('mendaftar transaksi termasuk yang di-void dengan rincian pembayaran', function () {
    getReport('sales/transactions?range=custom&from=2026-12-10&to=2026-12-11')
        ->assertOk()
        ->assertJsonPath('meta.total', 4)
        ->assertJsonPath('data.0.status', 'voided')
        ->assertJsonPath('data.0.gross_profit', 0)
        ->assertJsonPath('data.1.payments', ['cash' => 32000, 'qris' => 0, 'wallet' => 0, 'credit' => 0])
        ->assertJsonPath('data.1.cost', 20000)
        ->assertJsonPath('data.3.payments.wallet', 5000)
        ->assertJsonPath('data.3.member.member_number', $this->member->member_number);

    getReport('sales/transactions?range=custom&from=2026-12-10&to=2026-12-11&status=completed')->assertJsonPath('meta.total', 3);
});

it('menghitung nilai persediaan dari harga beli dan stok fisik', function () {
    // Gula 20 − 1 + 1 (void mengembalikan) − 2 = 18; kopi 30 − 6 = 24.
    getReport('stock')->assertOk()
        ->assertJsonPath('totals', ['products' => 2, 'stock_on_hand' => 42, 'stock_value' => 18 * 10000 + 24 * 2000])
        ->assertJsonPath('data.0.sku', 'GULA-1')
        ->assertJsonPath('data.0.stock_value', 180000)
        ->assertJsonPath('data.0.is_low_stock', false)
        ->assertJsonPath('valuation', [
            'method' => 'current_purchase_price',
            'description' => 'Nilai persediaan = stok fisik × harga beli saat laporan dibuat (2026-12-11 12:00 WIB).',
            'as_of' => '2026-12-11T12:00:00+07:00',
        ]);

    $this->gula->update(['min_stock' => 18]);
    getReport('stock?low_stock=1')->assertOk()->assertJsonPath('totals.products', 1)->assertJsonPath('data.0.is_low_stock', true);
});

it('melaporkan saldo anggota beserta masuk dan keluar dalam rentang', function () {
    $this->travelTo('2026-12-20 03:00:00');
    DB::transaction(fn () => app(WalletLedger::class)->record($this->member->wallet, WalletTransactionType::Adjustment, 7000, null, 'Koreksi'));

    getReport('wallets?range=custom&from=2026-12-11&to=2026-12-11')->assertOk()
        ->assertJsonPath('data.0.member_number', $this->member->member_number)
        ->assertJsonPath('data.0.credit', 0)
        ->assertJsonPath('data.0.debit', 5000)
        ->assertJsonPath('data.0.balance', 52000)
        ->assertJsonPath('totals', ['members' => 1, 'balance' => 52000, 'credit' => 0, 'debit' => 5000]);

    getReport('wallets?range=today')->assertOk()->assertJsonPath('data.0.credit', 7000)->assertJsonPath('data.0.debit', 0);
});

it('menyajikan dashboard admin', function () {
    getReport('dashboard')->assertOk()
        ->assertJsonPath('data.today', ['transactions' => 2, 'online_transactions' => 0, 'total' => 15000])
        ->assertJsonPath('data.active_members', 1)
        ->assertJsonPath('data.wallet_outstanding', 45000)
        ->assertJsonPath('data.low_stock.count', 0)
        ->assertJsonPath('data.orders_to_prepare', 0)
        ->assertJsonCount(7, 'data.chart_7d')
        ->assertJsonCount(30, 'data.chart_30d')
        ->assertJsonPath('data.chart_7d.5', ['date' => '2026-12-10', 'transactions' => 1, 'total' => 32000])
        ->assertJsonPath('data.chart_7d.6.total', 15000)
        ->assertJsonCount(4, 'data.recent_sales')
        ->assertJsonPath('data.recent_sales.0.total', 5000)
        ->assertJsonPath('data.recent_sales.0.member.id', $this->member->id)
        ->assertJsonPath('data.recent_sales.0.payment_methods', ['wallet'])
        ->assertJsonPath('data.recent_sales.1.member', null)
        ->assertJsonPath('data.recent_sales.1.payment_methods', ['cash'])
        ->assertJsonPath('data.top_products_30d.0.product_id', $this->kopi->id);
});

it('memuat dashboard saat stok di bawah minimum (AR-15)', function () {
    // Kolom stok BIGINT UNSIGNED: pengurutan tidak boleh menghasilkan nilai negatif di MySQL.
    $hampir = productWithStock(5, ['name' => 'Hampir habis', 'min_stock' => 6]);
    $kurang = productWithStock(4, ['name' => 'Deterjen Bubuk', 'min_stock' => 10]);

    getReport('dashboard')->assertOk()
        ->assertJsonPath('data.low_stock.count', 2)
        ->assertJsonPath('data.low_stock.items.0.id', $kurang->id)
        ->assertJsonPath('data.low_stock.items.0.stock_on_hand', 4)
        ->assertJsonPath('data.low_stock.items.1.id', $hampir->id);
});

it('hanya untuk admin', function (Role $role) {
    $this->actingAs(userWithRole($role));

    foreach (['dashboard', 'sales', 'sales/products', 'sales/transactions', 'stock', 'wallets'] as $uri) {
        $this->getJson('/api/v1/reports/'.$uri)->assertForbidden();
    }
})->with([Role::Kasir, Role::Anggota]);

it('menolak tamu', function () {
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/reports/dashboard')->assertUnauthorized();
});
