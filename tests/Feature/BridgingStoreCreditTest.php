<?php

use App\Enums\BridgingScope;
use App\Enums\Role;
use App\Models\IntegrationAccessLog;
use App\Models\Member;
use App\Models\Sale;
use App\Models\StoreCredit;
use App\Services\StoreCreditService;

/**
 * Jasa 1% per bulan, tenor 1–3, batas bawaan Rp 1.000.000. Potong gaji periode 2026-12 belum dibuat, jadi angsuran
 * pertama jatuh di 2026-12.
 */
beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    config([
        'koperasi.bridging.enabled' => true,
        'koperasi.bridging.environment' => 'sandbox',
        'koperasi.savings_loan.principal_rounding' => 100,
        'koperasi.store_credit.default_limit' => 1000000,
        'koperasi.store_credit.tenors' => [1, 2, 3],
        'koperasi.store_credit.service_rate_bp' => 100,
    ]);
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    openShiftFor($this->kasir);
    $this->budi = memberWithBalance(0, '135790', ['member_number' => 'SPR-0001', 'name' => 'Budi', 'usipa_customer_id' => 'PLG001']);
    $this->dewi = memberWithBalance(0, '135790', ['member_number' => 'SPR-0002', 'name' => 'Dewi', 'credit_limit' => 500000]);
    $this->token = integrationToken(integrationClient(), [BridgingScope::Store]);
});

function bridgingCredit(Member $member, int $amount = 64000, int $tenor = 2): StoreCredit
{
    $product = productWithStock(5, ['purchase_price' => 1000, 'selling_price' => $amount]);
    $bill = test()->actingAs(test()->kasir)->postJson('/api/v1/pos-bills', ['amount' => $amount, 'type' => 'credit'])->assertCreated()->json('data');
    test()->actingAs($member->user)->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790', 'tenor' => $tenor])->assertOk();
    test()->actingAs(test()->kasir);
    $saleId = postSale([
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
        'payments' => [['method' => 'credit', 'amount' => $amount, 'pos_bill_id' => $bill['id']]],
    ])->assertCreated()->json('data.id');
    test()->actingAs(test()->admin);

    return StoreCredit::query()->where('sale_id', $saleId)->sole();
}

function bridgingStore(string $path)
{
    return test()->withToken(test()->token)->getJson("/api/bridging/v1/store/{$path}");
}

it('mengirim kredit belanja, jadwal, dan pembayarannya', function () {
    $credit = bridgingCredit($this->budi);
    $this->travelTo('2026-12-12 03:00:00');
    [$payment] = app(StoreCreditService::class)->payInstallment($credit, $this->admin, 'bridging-kredit-1');
    $this->travelTo('2027-02-10 03:00:00');

    bridgingStore('credits')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.server_time', '2027-02-10T02:55:00Z')
        ->assertJsonPath('data.0', [
            'id' => $credit->id,
            'number' => $credit->number,
            'legacy_number' => null,
            'sale_number' => $credit->sale->number,
            'member_id' => $this->budi->id,
            'member_number' => 'SPR-0001',
            'usipa_customer_id' => 'PLG001',
            'amount' => 64000,
            'tenor' => 2,
            'service_rate_bp' => 100,
            'total_service' => 1280,
            'status' => 'active',
            'principal_paid' => 32000,
            'service_paid' => 640,
            'remaining_principal' => 32000,
            'remaining_service' => 640,
            'installments_paid' => 1,
            'created_at' => '2026-12-11T03:00:00Z',
            'paid_off_at' => null,
            'cancelled_at' => null,
            'updated_at' => '2026-12-12T03:00:00Z',
        ]);
    bridgingStore('credits?status=paid_off')->assertJsonCount(0, 'data');
    bridgingStore('credits?member_number=SPR-0002')->assertJsonCount(0, 'data');
    bridgingStore('credits?status=lain')->assertUnprocessable();

    bridgingStore("credits/{$credit->number}/installments")->assertOk()
        ->assertJsonPath('meta', ['credit_number' => $credit->number, 'status' => 'active', 'overdue_cutoff' => '2027-02'])
        ->assertJsonPath('data', [
            ['number' => 1, 'period' => '2026-12', 'principal' => 32000, 'service' => 640, 'total' => 32640, 'paid_at' => '2026-12-12T03:00:00Z', 'payment_id' => $payment->id, 'payment_type' => 'cash_installment', 'is_overdue' => false, 'deduction_failure' => null],
            ['number' => 2, 'period' => '2027-01', 'principal' => 32000, 'service' => 640, 'total' => 32640, 'paid_at' => null, 'payment_id' => null, 'payment_type' => null, 'is_overdue' => true, 'deduction_failure' => null],
        ]);
    bridgingStore('credits/KRD-TIDAK-ADA/installments')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    bridgingStore('credit-payments')->assertOk()
        ->assertJsonPath('meta.server_time', '2027-02-10T02:55:00Z')
        ->assertJsonPath('data', [[
            'id' => $payment->id, 'credit_number' => $credit->number, 'member_id' => $this->budi->id, 'member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001',
            'type' => 'cash_installment', 'principal' => 32000, 'service' => 640, 'total' => 32640, 'installment_numbers' => [1],
            'description' => $payment->description, 'created_at' => '2026-12-12T03:00:00Z',
        ]]);
    bridgingStore('credit-payments?credit_number=KRD-LAIN')->assertJsonCount(0, 'data');
});

it('mengirim ulang kredit yang dibatalkan dengan sisa nol dan tanpa tunggakan', function () {
    $credit = bridgingCredit($this->budi);
    $this->travelTo('2026-12-11 04:00:00');
    reverseSale(Sale::findOrFail($credit->sale_id), 'void', ['reason' => 'Batal'])->assertOk();

    bridgingStore('credits?updated_since=2026-12-11T03:30:00Z')->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'cancelled')
        ->assertJsonPath('data.0.remaining_principal', 0)
        ->assertJsonPath('data.0.remaining_service', 0)
        ->assertJsonPath('data.0.cancelled_at', '2026-12-11T04:00:00Z');
    $this->travelTo('2027-03-01 03:00:00');
    expect(array_column(bridgingStore("credits/{$credit->number}/installments")->json('data'), 'is_overdue'))->toBe([false, false]);
});

it('mengirim angsuran semua kredit dan tunggakannya sama dengan laporan pelanggan kredit', function () {
    $credit = bridgingCredit($this->budi, 64000, 3);
    $cancelled = bridgingCredit($this->dewi);
    reverseSale(Sale::findOrFail($cancelled->sale_id), 'void', ['reason' => 'Batal'])->assertOk();
    $this->travelTo('2027-02-10 03:00:00');

    $all = bridgingStore('credit-installments')->assertOk()->assertJsonCount(5, 'data')->json('data');
    expect(collect($all)->countBy('credit_status')->all())->toBe(['active' => 3, 'cancelled' => 2]);
    $single = bridgingStore("credits/{$credit->number}/installments")->json('data');
    expect(array_map(fn (array $r) => array_intersect_key($r, $single[0]), array_slice($all, 0, 3)))->toBe($single);

    $first = bridgingStore('credit-installments?overdue=1&limit=1')->assertJsonPath('meta.overdue_cutoff', '2027-02')->assertJsonPath('meta.has_more', true);
    $second = bridgingStore('credit-installments?overdue=1&limit=1&cursor='.$first->json('meta.next_cursor'))->assertJsonPath('meta.has_more', false);
    $overdue = collect([...$first->json('data'), ...$second->json('data')]);
    expect($overdue->pluck('period')->all())->toBe(['2026-12', '2027-01'])
        ->and($overdue->pluck('is_overdue')->all())->toBe([true, true]);
    $customers = collect($this->actingAs($this->admin)->getJson('/api/v1/reports/store-credit-customers')->assertOk()->json('data'))->pluck('overdue', 'member.member_number');
    expect($overdue->sum('total'))->toBe($customers['SPR-0001']);
    bridgingStore("credit-installments?credit_number={$cancelled->number}")->assertJsonCount(2, 'data')->assertJsonPath('data.0.is_overdue', false);
});

it('sisa hutang sama dengan laporan pelanggan kredit dan limit sama dengan laporan limit', function () {
    $service = app(StoreCreditService::class);
    $service->payInstallment(bridgingCredit($this->budi), $this->admin, 'bridging-sama-1');
    bridgingCredit($this->budi, 100000, 3);
    $service->payInstallment(bridgingCredit($this->dewi, 50000, 1), $this->admin, 'bridging-sama-2');

    $debt = collect(bridgingStore('credits')->json('data'))->groupBy('member_number')
        ->map(fn ($rows) => $rows->sum(fn (array $r) => $r['remaining_principal'] + $r['remaining_service']))->sortKeys()->all();
    $customers = collect($this->getJson('/api/v1/reports/store-credit-customers')->assertOk()->json('data'))->pluck('debt', 'member.member_number')->sortKeys()->all();
    expect($debt)->toBe($customers)->and($debt)->toBe(['SPR-0001' => 32640 + 103000, 'SPR-0002' => 0]);

    $limits = bridgingStore('credit-limits')->assertOk()->json('data');
    expect($limits)->toBe([
        ['member_id' => $this->budi->id, 'member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001', 'name' => 'Budi', 'limit' => 1000000, 'limit_source' => 'default', 'used' => 132000, 'available' => 868000],
        ['member_id' => $this->dewi->id, 'member_number' => 'SPR-0002', 'usipa_customer_id' => $this->dewi->usipa_customer_id, 'name' => 'Dewi', 'limit' => 500000, 'limit_source' => 'member', 'used' => 0, 'available' => 500000],
    ]);
    $report = $this->getJson('/api/v1/reports/store-credit-limits')->assertOk()->json('data');
    expect(array_map(fn (array $r) => [$r['member']['id'], $r['limit'], $r['used'], $r['available']], $report))
        ->toBe(array_map(fn (array $r) => [$r['member_id'], $r['limit'], $r['used'], $r['available']], $limits));
});

it('tidak melewatkan kredit dan pembayaran yang berubah di tengah sinkron', function () {
    $credits = [bridgingCredit($this->budi), bridgingCredit($this->dewi)];
    $this->travelTo('2026-12-11 04:00:00');
    $first = bridgingStore('credits?limit=1')->assertJsonPath('data.0.id', $credits[0]->id);
    app(StoreCreditService::class)->payInstallment($credits[0], $this->admin, 'bridging-tengah-1');

    $second = bridgingStore('credits?limit=1&cursor='.$first->json('meta.next_cursor'))->assertJsonPath('data.0.id', $credits[1]->id);
    bridgingStore('credits?limit=1&cursor='.$second->json('meta.next_cursor'))
        ->assertJsonPath('data.0.id', $credits[0]->id)
        ->assertJsonPath('data.0.installments_paid', 1)
        ->assertJsonPath('meta.has_more', false);

    // Pembayaran bertanda waktu sebelum sinkron, tetapi baru tersimpan sesudahnya.
    $this->travelTo('2026-12-11 05:00:00');
    $serverTime = bridgingStore('credit-payments')->json('meta.server_time');
    $this->travelTo('2026-12-11 04:59:00');
    app(StoreCreditService::class)->payInstallment($credits[1], $this->admin, 'bridging-tengah-2');
    $this->travelTo('2026-12-11 05:10:00');
    bridgingStore("credit-payments?updated_since={$serverTime}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.credit_number', $credits[1]->number);
    bridgingStore("credits?updated_since={$serverTime}")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $credits[1]->id);
});

it('mensyaratkan cakupan store dan mencatat jumlah baris', function () {
    $credit = bridgingCredit($this->budi);
    $loans = integrationToken(integrationClient(name: 'Hanya pinjaman'), [BridgingScope::Loans]);
    foreach (['credits', "credits/{$credit->number}/installments", 'credit-installments', 'credit-payments', 'credit-limits'] as $path) {
        $this->withToken($loans)->getJson("/api/bridging/v1/store/{$path}")->assertForbidden()->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
        bridgingStore($path)->assertOk();
    }

    expect(IntegrationAccessLog::query()->whereNotNull('rows')->orderBy('id')->pluck('rows')->all())->toBe([1, 2, 2, 0, 2]);
});
