<?php

use App\Enums\ErrorCode;
use App\Enums\MemberStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\AuditLog;
use App\Models\Member;
use App\Models\Order;
use App\Models\Rank;
use App\Models\Sale;
use App\Models\StoreCredit;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\SaleService;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    config([
        'koperasi.store_credit.default_limit' => 100000,
        'koperasi.store_credit.tenors' => [1, 2, 3],
        'koperasi.store_credit.service_rate_bp' => 100,
    ]);
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    $this->shift = openShiftFor($this->kasir, 100000);
    $this->member = memberWithBalance(0);
    $this->gula = productWithStock(50, ['purchase_price' => 12000, 'selling_price' => 16000]);
});

function createCreditBill(User $kasir, int $amount): TestResponse
{
    return test()->actingAs($kasir)->postJson('/api/v1/pos-bills', ['amount' => $amount, 'type' => 'credit']);
}

function authorizeCreditBill(Member $member, string $code, ?int $tenor, string $pin = '135790'): TestResponse
{
    return test()->actingAs($member->user)->postJson("/api/v1/me/pos-bills/{$code}/authorize", array_filter(['pin' => $pin, 'tenor' => $tenor]));
}

/**
 * Tagihan kredit yang sudah disetujui anggota; mengembalikan data tagihan dari sisi kasir.
 *
 * @return array<string, mixed>
 */
function authorizedCreditBill(User $kasir, Member $member, int $amount, int $tenor = 3): array
{
    $bill = createCreditBill($kasir, $amount)->assertCreated()->json('data');
    authorizeCreditBill($member, $bill['code'], $tenor)->assertOk();

    return $bill;
}

/**
 * @param  list<array<string, mixed>>  $extraPayments
 */
function payWithCredit(User $kasir, int $billId, int $amount, int $quantity = 4, array $extraPayments = []): TestResponse
{
    test()->actingAs($kasir);

    return postSale([
        'items' => [['product_id' => test()->gula->id, 'quantity' => $quantity]],
        'payments' => [['method' => 'credit', 'amount' => $amount, 'pos_bill_id' => $billId], ...$extraPayments],
    ]);
}

it('menjual dengan kredit: anggota memilih tenor dan menyetujui dengan PIN, kasir menyelesaikan, jadwal angsuran terbentuk', function () {
    $bill = createCreditBill($this->kasir, 64000)
        ->assertCreated()
        ->assertJsonPath('data.type', 'credit')
        ->assertJsonPath('data.credit_amount', null)
        ->json('data');

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$bill['code']}")
        ->assertOk()
        ->assertJsonPath('data.type', 'credit')
        ->assertJsonPath('data.wallet_amount', 0)
        ->assertJsonPath('data.remaining_amount', 0)
        ->assertJsonPath('data.can_authorize', true)
        ->assertJsonPath('data.credit.limit', 100000)
        ->assertJsonPath('data.credit.available', 100000)
        ->assertJsonPath('data.credit.tenor', null)
        ->assertJsonCount(3, 'data.credit.options')
        ->assertJsonPath('data.credit.options.2.tenor', 3)
        ->assertJsonPath('data.credit.options.2.monthly_service', 640)
        ->assertJsonPath('data.credit.options.2.total', 65920)
        ->assertJsonPath('data.credit.options.2.installments.0', ['number' => 1, 'period' => '2026-12', 'principal' => 21400, 'service' => 640, 'total' => 22040]);

    authorizeCreditBill($this->member, $bill['code'], null)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors('tenor');
    authorizeCreditBill($this->member, $bill['code'], 6)->assertUnprocessable()->assertJsonValidationErrors('tenor');
    authorizeCreditBill($this->member, $bill['code'], 3, '999999')->assertUnprocessable()->assertJsonPath('code', 'PIN_INVALID');

    authorizeCreditBill($this->member, $bill['code'], 3)
        ->assertOk()
        ->assertJsonPath('data.status', 'authorized')
        ->assertJsonPath('data.credit.tenor', 3);
    expect(StoreCredit::query()->count())->toBe(0);

    $this->actingAs($this->kasir)->getJson("/api/v1/pos-bills/{$bill['id']}")
        ->assertJsonPath('data.status', 'authorized')
        ->assertJsonPath('data.member.member_number', $this->member->member_number)
        ->assertJsonPath('data.credit_amount', 64000)
        ->assertJsonPath('data.credit_tenor', 3)
        ->assertJsonPath('data.remaining_amount', 0);

    $sale = payWithCredit($this->kasir, $bill['id'], 64000)
        ->assertCreated()
        ->assertJsonPath('data.member.id', $this->member->id)
        ->assertJsonPath('data.payments.0.method', 'credit')
        ->assertJsonPath('data.payments.0.pos_bill_id', $bill['id'])
        ->assertJsonPath('data.store_credit.number', 'KRD-2612-0001')
        ->assertJsonPath('data.store_credit.status', 'active')
        ->json('data');

    $credit = StoreCredit::query()->with('installments')->sole();
    expect($credit->member_id)->toBe($this->member->id)
        ->and($credit->sale_id)->toBe($sale['id'])
        ->and($credit->amount)->toBe(64000)
        ->and($credit->service_rate_bp)->toBe(100)
        ->and($credit->total_service)->toBe(1920)
        ->and($credit->installments->map->only(['period', 'principal', 'service'])->all())->toBe([
            ['period' => '2026-12', 'principal' => 21400, 'service' => 640],
            ['period' => '2027-01', 'principal' => 21400, 'service' => 640],
            ['period' => '2027-02', 'principal' => 21200, 'service' => 640],
        ]);

    $this->getJson("/api/v1/pos-bills/{$bill['id']}")->assertJsonPath('data.status', 'completed')->assertJsonPath('data.sale_number', $sale['number']);
    $this->getJson("/api/v1/sales/{$sale['id']}/receipt")
        ->assertOk()
        ->assertJsonPath('data.store_credit.number', 'KRD-2612-0001')
        ->assertJsonPath('data.store_credit.total_service', 1920)
        ->assertJsonPath('data.store_credit.installments.2', ['number' => 3, 'period' => '2027-02', 'principal' => 21200, 'service' => 640, 'total' => 21840]);

    expect(app(CashShiftService::class)->summarize($this->shift)['payments'])->toBe(['cash' => 0, 'wallet' => 0, 'qris' => 0, 'credit' => 64000]);

    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$bill['code']}")
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completed.credit_number', 'KRD-2612-0001');
    $this->getJson('/api/v1/me/store-credit')
        ->assertOk()
        ->assertJsonPath('data.limit', 100000)
        ->assertJsonPath('data.limit_source', 'default')
        ->assertJsonPath('data.used', 64000)
        ->assertJsonPath('data.available', 36000)
        ->assertJsonPath('data.has_overdue', false)
        ->assertJsonPath('data.tenors', [1, 2, 3]);
    $this->getJson('/api/v1/me/store-credits')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.number', 'KRD-2612-0001')
        ->assertJsonPath('data.0.outstanding', 65920);
    $this->getJson("/api/v1/me/store-credits/{$credit->id}")
        ->assertOk()
        ->assertJsonPath('data.sale.number', $sale['number'])
        ->assertJsonCount(3, 'data.installments')
        ->assertJsonPath('data.installments.0.is_overdue', false);
});

it('menerima kredit bersama tunai dan menolak pembayaran yang tidak cocok dengan tagihan', function () {
    $bill = authorizedCreditBill($this->kasir, $this->member, 50000, 2);

    payWithCredit($this->kasir, $bill['id'], 40000, 4, [['method' => 'cash', 'amount' => 24000, 'cash_received' => 24000]])
        ->assertUnprocessable()->assertJsonValidationErrors('payments.0.amount');
    $this->actingAs($this->kasir);
    postSale(['items' => [['product_id' => $this->gula->id, 'quantity' => 4]], 'payments' => [['method' => 'credit', 'amount' => 64000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('payments.0.pos_bill_id');

    $walletBill = $this->postJson('/api/v1/pos-bills', ['amount' => 64000])->assertCreated()->assertJsonPath('data.type', 'wallet')->json('data');
    payWithCredit($this->kasir, $walletBill['id'], 64000)->assertUnprocessable()->assertJsonPath('code', 'POS_BILL_CLOSED');
    $this->getJson("/api/v1/pos-bills/{$bill['id']}")->assertJsonPath('data.status', 'authorized');

    payWithCredit($this->kasir, $bill['id'], 50000, 4, [['method' => 'cash', 'amount' => 14000, 'cash_received' => 20000]])
        ->assertCreated()
        ->assertJsonPath('data.payments.1.change_amount', 6000);

    $credit = StoreCredit::query()->with('installments')->sole();
    expect($credit->amount)->toBe(50000)
        ->and($credit->tenor)->toBe(2)
        ->and($credit->installments->pluck('principal')->all())->toBe([25000, 25000]);
});

it('membatasi kredit dengan limit anggota, lalu pangkat, lalu bawaan, dan memeriksa ulang saat finalisasi', function () {
    $rank = Rank::factory()->create(['credit_limit' => 70000]);
    $this->member->update(['rank_id' => $rank->id]);

    $first = createCreditBill($this->kasir, 64000)->assertCreated()->json('data');
    $this->actingAs($this->member->user)->getJson('/api/v1/me/store-credit')->assertJsonPath('data.limit', 70000)->assertJsonPath('data.limit_source', 'rank');

    $kasir2 = userWithRole(Role::Kasir);
    openShiftFor($kasir2);
    $second = createCreditBill($kasir2, 32000)->assertCreated()->json('data');

    authorizeCreditBill($this->member, $first['code'], 1)->assertOk();
    authorizeCreditBill($this->member, $second['code'], 1)->assertOk();

    payWithCredit($this->kasir, $first['id'], 64000)->assertCreated();
    payWithCredit($kasir2, $second['id'], 32000, 2)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'STORE_CREDIT_LIMIT_EXCEEDED');
    expect(StoreCredit::query()->count())->toBe(1);

    $third = createCreditBill($kasir2, 32000)->assertCreated()->json('data');
    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$third['code']}")
        ->assertJsonPath('data.can_authorize', false)
        ->assertJsonPath('data.credit.available', 6000);
    authorizeCreditBill($this->member, $third['code'], 1)->assertUnprocessable()->assertJsonPath('code', 'STORE_CREDIT_LIMIT_EXCEEDED');

    $this->member->update(['credit_limit' => 200000]);
    $this->member->user->refresh();
    $this->getJson('/api/v1/me/store-credit')->assertJsonPath('data.limit', 200000)->assertJsonPath('data.limit_source', 'member')->assertJsonPath('data.available', 136000);
    authorizeCreditBill($this->member, $third['code'], 1)->assertOk();

    $this->member->update(['credit_limit' => 0]);
    $this->member->user->refresh();
    $fourth = createCreditBill($this->kasir, 16000)->assertCreated()->json('data');
    authorizeCreditBill($this->member, $fourth['code'], 1)->assertUnprocessable()->assertJsonPath('code', 'STORE_CREDIT_LIMIT_EXCEEDED');
});

it('menolak kredit baru bila ada angsuran menunggak atau akun anggota nonaktif', function () {
    $bill = authorizedCreditBill($this->kasir, $this->member, 32000, 2);
    payWithCredit($this->kasir, $bill['id'], 32000, 2)->assertCreated();

    $this->travelTo('2027-01-05 03:00:00');
    $next = createCreditBill($this->kasir, 16000)->assertCreated()->json('data');
    $this->actingAs($this->member->user)->getJson("/api/v1/me/pos-bills/{$next['code']}")
        ->assertJsonPath('data.credit.has_overdue', true)
        ->assertJsonPath('data.can_authorize', false);
    authorizeCreditBill($this->member, $next['code'], 1)->assertUnprocessable()->assertJsonPath('code', 'STORE_CREDIT_OVERDUE');

    $credit = StoreCredit::query()->sole();
    $this->getJson("/api/v1/me/store-credits/{$credit->id}")->assertJsonPath('data.installments.0.is_overdue', true)->assertJsonPath('data.installments.1.is_overdue', false);
    $this->actingAs($this->admin)->getJson('/api/v1/store-credits?overdue=true')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/store-credits?overdue=false')->assertJsonCount(0, 'data');

    $other = memberWithBalance(0);
    $other->update(['status' => MemberStatus::Inactive]);
    $bill = createCreditBill($this->kasir, 16000)->assertCreated()->json('data');
    authorizeCreditBill($other, $bill['code'], 1)->assertForbidden();
});

it('membatalkan kredit saat penjualan di-void dan mengembalikan limit', function () {
    $bill = authorizedCreditBill($this->kasir, $this->member, 64000);
    $saleId = payWithCredit($this->kasir, $bill['id'], 64000)->assertCreated()->json('data.id');

    reverseSale(Sale::query()->findOrFail($saleId), 'void', ['reason' => 'Salah input barang', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertOk()
        ->assertJsonPath('data.status', 'voided')
        ->assertJsonPath('data.reversal.cash_refunded', 0)
        ->assertJsonPath('data.reversal.credit_cancelled', 64000)
        ->assertJsonPath('data.store_credit.status', 'cancelled');

    $credit = StoreCredit::query()->sole();
    expect($credit->status->value)->toBe('cancelled')
        ->and($credit->cancelled_at)->not->toBeNull()
        ->and($credit->sale_reversal_id)->not->toBeNull();

    $this->actingAs($this->member->user)->getJson('/api/v1/me/store-credit')->assertJsonPath('data.used', 0)->assertJsonPath('data.available', 100000);
    $this->getJson("/api/v1/me/store-credits/{$credit->id}")->assertJsonPath('data.outstanding', 0)->assertJsonPath('data.status', 'cancelled');
    expect(AuditLog::query()->where('action', 'sale.voided')->sole()->new_values)->toMatchArray(['credit_cancelled' => 64000, 'credit_number' => 'KRD-2612-0001']);
});

it('menolak kredit untuk pesanan online', function () {
    $this->actingAs($this->kasir)->postJson('/api/v1/pos-bills', ['amount' => 16000, 'type' => 'credit', 'order_id' => 999])
        ->assertUnprocessable()->assertJsonValidationErrors('order_id');

    $payments = [['method' => PaymentMethod::Credit, 'amount' => 16000, 'cash_received' => null, 'pay_token_id' => null, 'pos_bill_id' => 1, 'qris_payment_id' => null]];
    expect(fn () => app(SaleService::class)->createForOrder($this->kasir, new Order, '1234', $payments, 'kunci-pesanan', 'hash'))
        ->toThrow(fn (BusinessException $e) => expect($e->errorCode)->toBe(ErrorCode::ValidationFailed)->and($e->errors)->toHaveKey('payments.0.method'));
});

it('hanya admin yang melihat seluruh kredit; anggota hanya melihat miliknya', function () {
    $bill = authorizedCreditBill($this->kasir, $this->member, 64000);
    payWithCredit($this->kasir, $bill['id'], 64000)->assertCreated();
    $credit = StoreCredit::query()->sole();

    $this->actingAs($this->kasir)->getJson('/api/v1/store-credits')->assertForbidden();
    $this->getJson("/api/v1/store-credits/{$credit->id}")->assertForbidden();
    $this->getJson("/api/v1/members/{$this->member->id}/store-credit")->assertForbidden();
    $this->getJson('/api/v1/me/store-credit')->assertForbidden();

    $other = memberWithBalance(0);
    $this->actingAs($other->user)->getJson("/api/v1/me/store-credits/{$credit->id}")->assertNotFound();
    $this->getJson('/api/v1/me/store-credits')->assertJsonCount(0, 'data');

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/store-credits?status=active&q='.$this->member->member_number)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.member.id', $this->member->id);
    $this->getJson("/api/v1/store-credits?member_id={$other->id}")->assertJsonCount(0, 'data');
    $this->getJson('/api/v1/store-credits?status=cancelled')->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/store-credits/{$credit->id}")->assertOk()->assertJsonCount(3, 'data.installments');
    $this->getJson("/api/v1/members/{$this->member->id}/store-credit")
        ->assertOk()
        ->assertJsonPath('data.used', 64000)
        ->assertJsonPath('data.service_rate_bp', 100);
});

it('mengatur batas kredit per pangkat dan per anggota dengan log audit', function () {
    $rank = Rank::factory()->create();
    $this->actingAs($this->admin);

    $this->putJson("/api/v1/ranks/{$rank->id}", ['credit_limit' => 500000])->assertOk()->assertJsonPath('data.credit_limit', 500000);
    $this->putJson("/api/v1/members/{$this->member->id}", ['credit_limit' => 750000])->assertOk()->assertJsonPath('data.credit_limit', 750000);
    $this->putJson("/api/v1/members/{$this->member->id}", ['credit_limit' => 1500])->assertUnprocessable()->assertJsonValidationErrors('credit_limit');
    $this->putJson("/api/v1/members/{$this->member->id}", ['credit_limit' => null])->assertOk()->assertJsonPath('data.credit_limit', null);

    expect(AuditLog::query()->where('action', 'rank.credit_limit_changed')->sole()->new_values)->toBe(['credit_limit' => 500000])
        ->and(AuditLog::query()->where('action', 'member.credit_limit_changed')->count())->toBe(2);
});

it('memasukkan kredit ke kolom Kredit rekap belanja anggota dan rekap bulanan', function () {
    $bill = authorizedCreditBill($this->kasir, $this->member, 50000);
    payWithCredit($this->kasir, $bill['id'], 50000, 4, [['method' => 'cash', 'amount' => 14000, 'cash_received' => 14000]])->assertCreated();

    $this->actingAs($this->admin);
    $this->getJson('/api/v1/reports/member-purchases?from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->assertJsonPath('data.0.credit', 50000)
        ->assertJsonPath('data.0.cash', 14000)
        ->assertJsonPath('totals.credit', 50000);
    $this->getJson('/api/v1/reports/monthly?period=2026-12')
        ->assertOk()
        ->assertJsonPath('data.sales.credit', 50000);
});

it('menghitung jasa negatif di rekap belanja anggota untuk barang yang dijual di bawah harga beli', function () {
    $rugi = productWithStock(5, ['purchase_price' => 20000, 'selling_price' => 16000]);
    $bill = authorizedCreditBill($this->kasir, $this->member, 16000, 1);
    $this->actingAs($this->kasir);
    postSale([
        'items' => [['product_id' => $rugi->id, 'quantity' => 1]],
        'payments' => [['method' => 'credit', 'amount' => 16000, 'pos_bill_id' => $bill['id']]],
    ])->assertCreated();

    $this->actingAs($this->admin)->getJson('/api/v1/reports/member-purchases?from=2026-12-01&to=2026-12-31')
        ->assertOk()
        ->assertJsonPath('data.0.service', -4000)
        ->assertJsonPath('data.0.credit', 16000);
});
