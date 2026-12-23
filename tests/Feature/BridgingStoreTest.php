<?php

use App\Enums\BridgingScope;
use App\Enums\Role;
use App\Models\IntegrationAccessLog;
use App\Models\Member;
use App\Models\Sale;
use App\Models\Supplier;
use Database\Seeders\BridgingSandboxSeeder;

/**
 * November (closed): pembelian gula ×10, tunai gula ×2 (32.000), kopi ×4 milik Budi (saldo 6.000 + tunai 4.000),
 * gula ×1 di-void, pembelian yang dibatalkan, opname kopi −1. Desember (open): tunai gula ×1.
 */
beforeEach(function () {
    config(['koperasi.bridging.enabled' => true, 'koperasi.bridging.environment' => 'sandbox']);
    $this->travelTo('2026-11-05 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir, ['name' => 'Kasir Satu']);
    $this->token = integrationToken(integrationClient(), [BridgingScope::Store]);
});

function bridgingStoreData(): void
{
    $t = test();
    $t->gula = productWithStock(20, ['sku' => 'GULA-1', 'name' => 'Gula 1 kg', 'purchase_price' => 10000, 'selling_price' => 16000]);
    $t->kopi = productWithStock(30, ['sku' => 'KOPI-1', 'name' => 'Kopi sachet', 'purchase_price' => 2000, 'selling_price' => 2500]);
    $t->gula->barcodes()->create(['barcode' => '8990001']);
    $t->budi = memberWithBalance(6000, '135790', ['member_number' => 'SPR-0001', 'name' => 'Budi', 'usipa_customer_id' => 'PLG001']);
    $supplier = Supplier::query()->create(['name' => 'CV Sumber']);

    $t->actingAs($t->admin);
    $purchase = fn (string $invoice, int $quantity) => $t->postJson('/api/v1/purchases', ['supplier_id' => $supplier->id, 'invoice_number' => $invoice, 'purchased_on' => '2026-11-05',
        'items' => [['product_id' => $t->gula->id, 'quantity' => $quantity, 'unit_cost' => 10000]]])->assertCreated()->json('data.id');
    $purchase('N-1', 10);
    $t->postJson('/api/v1/purchases/'.$purchase('N-2', 5).'/void', ['reason' => 'Salah input'])->assertOk();

    openShiftFor($t->kasir);
    $t->actingAs($t->kasir);
    postSale(cashSalePayload([[$t->gula, 2]], 32000))->assertCreated();
    $code = $t->actingAs($t->budi->user)->postJson('/api/v1/me/pay-tokens', ['pin' => '135790'])->assertCreated()->json('data.code');
    $token = $t->actingAs($t->kasir)->postJson('/api/v1/pay-tokens/claim', ['code' => $code, 'amount_due' => 10000])->assertOk()->json('data.id');
    postSale(['items' => [['product_id' => $t->kopi->id, 'quantity' => 4]], 'payments' => [
        ['method' => 'wallet', 'amount' => 6000, 'pay_token_id' => $token],
        ['method' => 'cash', 'amount' => 4000, 'cash_received' => 4000],
    ]])->assertCreated();
    $voided = Sale::findOrFail(postSale(cashSalePayload([[$t->gula, 1]], 16000))->json('data.id'));
    reverseSale($voided, 'void', ['reason' => 'Batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])->assertOk();

    $t->actingAs($t->admin);
    $id = $t->postJson('/api/v1/stocktakes', [])->assertCreated()->json('data.id');
    $t->putJson("/api/v1/stocktakes/{$id}/items", ['items' => [['product_id' => $t->kopi->id, 'counted_quantity' => 25]]])->assertOk();
    $t->postJson("/api/v1/stocktakes/{$id}/confirm")->assertOk();

    $t->travelTo('2026-12-22 03:00:00');
    $t->actingAs($t->kasir);
    postSale(cashSalePayload([[$t->gula, 1]], 16000))->assertCreated();
    $t->actingAs($t->admin);
}

it('laporan toko per periode sama dengan laporan dan ekspor API utama', function () {
    bridgingStoreData();
    $get = fn (string $path) => $this->withToken($this->token)->getJson("/api/bridging/v1/store/{$path}?period=2026-11")->assertOk()
        ->assertJsonPath('meta.period', '2026-11')->assertJsonPath('meta.period_status', 'closed')->json('data');
    $range = 'range=custom&from=2026-11-01&to=2026-11-30';

    $monthly = $get('monthly');
    expect($monthly)->toBe($this->getJson('/api/v1/reports/monthly?period=2026-11')->assertOk()->json('data'))
        ->and($monthly['sales'])->toBe(['total' => 42000, 'cash' => 36000, 'credit' => 0, 'coupon' => 0, 'wallet' => 6000, 'transfer' => 0])
        ->and([$monthly['cost'], $monthly['service'], $monthly['purchases']])->toBe([28000, 14000, ['count' => 1, 'total' => 100000]]);

    $csv = fn (string $url) => (function (array $rows) {
        return array_map(fn (array $row) => array_combine($rows[0], $row), array_slice($rows, 1));
    })(csvRows($this->get("{$url}&format=csv")->assertOk()));

    $members = $get('member-purchases');
    $expected = $csv("/api/v1/reports/member-purchases?{$range}");
    expect($members)->toBe([['member_id' => $this->budi->id, 'member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001', 'name' => 'Budi', 'rank' => $this->budi->rank?->name,
        'transactions' => 1, 'cash' => 4000, 'credit' => 0, 'coupon' => 0, 'wallet' => 6000, 'transfer' => 0, 'total' => 10000, 'service' => 2000]])
        ->and(array_map(fn (array $r) => [$r['nrp_nip'], (int) $r['tunai'], (int) $r['saldo'], (int) $r['total_belanja'], (int) $r['total_jasa']], $expected))
        ->toBe(array_map(fn (array $r) => [$r['member_number'], $r['cash'], $r['wallet'], $r['total'], $r['service']], $members));

    $products = $get('products-sold');
    expect($products)->toHaveCount(2)
        ->and(array_map(fn (array $r) => [$r['sku'], (int) $r['qty'], (int) $r['omzet'], (int) $r['hpp'], (int) $r['laba_kotor']], $csv("/api/v1/reports/sales/products?{$range}")))
        ->toBe(array_map(fn (array $r) => [$r['sku'], $r['quantity'], $r['revenue'], $r['cost'], $r['service']], $products))
        ->and($products[1]['barcodes'])->toBe(['8990001']);

    $purchases = $get('purchases');
    expect($purchases)->toHaveCount(1)
        ->and($purchases[0])->toMatchArray(['supplier_invoice_number' => 'N-1', 'supplier' => 'CV Sumber', 'purchased_on' => '2026-11-05', 'due_date' => null, 'payment_method' => null])
        ->and(array_map(fn (array $r) => [$r['nomor'], (int) $r['qty_item'], (int) $r['total_belanja'], (int) $r['nilai_jual_hpj'], (int) $r['estimasi_jasa']], $csv('/api/v1/purchases?from=2026-11-01&to=2026-11-30')))
        ->toBe([[$purchases[0]['number'], $purchases[0]['quantity'], $purchases[0]['total'], $purchases[0]['selling_value'], $purchases[0]['estimated_service']]])
        ->and([$purchases[0]['quantity'], $purchases[0]['total'], $purchases[0]['selling_value'], $purchases[0]['estimated_service']])->toBe([10, 100000, 160000, 60000]);

    $stocktakes = $get('stocktakes');
    expect($stocktakes)->toHaveCount(1)
        ->and($stocktakes[0])->toMatchArray(['sku' => 'KOPI-1', 'system_quantity' => 26, 'counted_quantity' => 25, 'difference' => -1, 'difference_cost' => -2000, 'difference_price' => -2500, 'confirmed_at' => '2026-11-05T03:00:00Z'])
        ->and(array_map(fn (array $r) => [$r['no_opname'], (int) $r['selisih'], (int) $r['selisih_hpp'], (int) $r['selisih_hpj']], $csv("/api/v1/reports/stocktakes?{$range}")))
        ->toBe([[$stocktakes[0]['stocktake_number'], -1, -2000, -2500]]);
});

it('menolak bulan berjalan kecuali include_open dan menolak periode yang tidak valid', function (string $path) {
    $this->travelTo('2026-12-22 03:00:00');
    $url = "/api/bridging/v1/store/{$path}";

    $this->withToken($this->token)->getJson("{$url}?period=2026-12")->assertConflict()->assertJsonPath('code', 'PERIOD_NOT_CLOSED');
    $this->withToken($this->token)->getJson("{$url}?period=2026-12&include_open=1")->assertOk()->assertJsonPath('meta.period_status', 'open');
    $this->withToken($this->token)->getJson("{$url}?period=2027-01&include_open=1")->assertUnprocessable()->assertJsonValidationErrors('period');
    $this->withToken($this->token)->getJson($url)->assertUnprocessable()->assertJsonValidationErrors('period');

    // 1 Januari 00.30 WIB: Desember sudah lewat walau tanggal UTC masih 31 Desember.
    $this->travelTo('2026-12-31 17:30:00');
    $this->withToken($this->token)->getJson("{$url}?period=2026-12")->assertOk()->assertJsonPath('meta.period_status', 'closed');
})->with(['monthly', 'member-purchases', 'products-sold', 'purchases', 'stocktakes']);

it('mengirim persediaan sama dengan laporan stok dan membaginya per halaman', function () {
    bridgingStoreData();
    productWithStock(9, ['is_active' => false]);

    $first = $this->withToken($this->token)->getJson('/api/bridging/v1/store/stock?limit=1')->assertOk()
        ->assertJsonPath('data.0', ['id' => $this->gula->id, 'sku' => 'GULA-1', 'barcodes' => ['8990001'], 'name' => 'Gula 1 kg', 'category' => $this->gula->category->name, 'unit' => $this->gula->unit->name,
            'stock' => 27, 'purchase_price' => 10000, 'selling_price' => 16000, 'stock_value' => 270000]);
    $second = $this->withToken($this->token)->getJson('/api/bridging/v1/store/stock?limit=1&cursor='.$first->json('meta.next_cursor'))->assertOk()
        ->assertJsonPath('meta.has_more', false);

    $report = $this->getJson('/api/v1/reports/stock?sort=name')->assertOk()->json('data');
    expect(array_map(fn (array $r) => [$r['id'], $r['stock_on_hand'], $r['stock_value']], $report))
        ->toBe(array_map(fn (array $r) => [$r['id'], $r['stock'], $r['stock_value']], [...$first->json('data'), ...$second->json('data')]));
});

it('mengirim transaksi tanpa rincian barang dan mengirim ulang transaksi yang diretur', function () {
    bridgingStoreData();
    $sales = $this->withToken($this->token)->getJson('/api/bridging/v1/store/sales')->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('meta.server_time', '2026-12-22T02:55:00Z')
        ->json('data');
    $second = Sale::query()->where('member_id', $this->budi->id)->sole();
    expect(collect($sales)->firstWhere('id', $second->id))->toBe([
        'id' => $second->id, 'number' => $second->number, 'completed_at' => '2026-11-05T03:00:00Z', 'source' => 'kasir', 'status' => 'completed', 'reversed_at' => null,
        'cashier' => 'Kasir Satu', 'member_id' => $this->budi->id, 'member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001',
        'subtotal' => 10000, 'discount' => 0, 'total' => 10000,
        'payments' => ['cash' => 4000, 'credit' => 0, 'coupon' => 0, 'wallet' => 6000, 'transfer' => 0],
        'cost' => 8000, 'service' => 2000, 'updated_at' => '2026-11-05T03:00:00Z',
    ])->and(collect($sales)->firstWhere('status', 'voided'))->toMatchArray(['total' => 16000, 'service' => 0, 'reversed_at' => '2026-11-05T03:00:00Z', 'member_id' => null]);

    // Transaksi terakhir diretur sesudah sinkron: muncul lagi dengan status baru.
    $last = Sale::query()->latest('id')->firstOrFail();
    $this->travelTo('2026-12-22 05:00:00');
    openShiftFor($this->admin);
    reverseSale($last, 'return', ['reason' => 'Rusak'])->assertOk();
    $this->withToken($this->token)->getJson('/api/bridging/v1/store/sales?updated_since=2026-12-22T04:55:00Z')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $last->id)
        ->assertJsonPath('data.0.status', 'returned')
        ->assertJsonPath('data.0.reversed_at', '2026-12-22T05:00:00Z');

    $this->withToken($this->token)->getJson('/api/bridging/v1/store/sales?member_number=SPR-0001')->assertJsonCount(1, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/store/sales?status=voided')->assertJsonCount(1, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/store/sales?status=batal')->assertUnprocessable();
});

it('mensyaratkan cakupan store dan mencatat jumlah baris', function () {
    bridgingStoreData();
    $members = integrationToken(integrationClient(name: 'Tanpa toko'), [BridgingScope::Members]);
    foreach (['monthly', 'member-purchases', 'products-sold', 'purchases', 'stocktakes', 'stock', 'sales'] as $path) {
        $this->withToken($members)->getJson("/api/bridging/v1/store/{$path}?period=2026-11")->assertForbidden()->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
    }
    $this->withToken($this->token)->getJson('/api/bridging/v1/store/products-sold?period=2026-11')->assertOk();

    expect(IntegrationAccessLog::query()->latest('id')->value('rows'))->toBe(2);
});

it('seeder sandbox mengisi setiap endpoint toko dengan data yang konsisten', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $this->seed(BridgingSandboxSeeder::class);

    expect(now()->toDateTimeString())->toBe('2026-12-22 03:00:00')
        ->and(Sale::query()->pluck('status')->countBy(fn ($s) => $s->value)->all())->toBe(['completed' => 8, 'returned' => 1, 'voided' => 2])
        ->and(Member::query()->count())->toBe(50);
    foreach (['member-purchases', 'products-sold', 'purchases', 'stocktakes'] as $path) {
        expect($this->withToken($this->token)->getJson("/api/bridging/v1/store/{$path}?period=2026-11")->assertOk()->json('data'))->not->toBeEmpty();
    }
    foreach (['2026-10' => 2, '2026-11' => 2, '2026-12' => 4] as $period => $transactions) {
        $this->withToken($this->token)->getJson("/api/bridging/v1/store/monthly?include_open=1&period={$period}")->assertJsonPath('data.transactions', $transactions);
    }
    expect(collect($this->withToken($this->token)->getJson('/api/bridging/v1/store/credits')->json('data'))->pluck('installments_paid', 'status')->all())
        ->toBe(['active' => 1, 'paid_off' => 1, 'cancelled' => 0]);
    $this->artisan('stock:check')->assertSuccessful();
    $this->artisan('wallet:check')->assertSuccessful();
});
