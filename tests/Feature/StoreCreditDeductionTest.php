<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\Member;
use App\Models\Sale;
use App\Models\StoreCredit;
use App\Models\StoreCreditPayment;
use App\Services\LoanService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Kredit belanja di potong gaji simpan pinjam (KB2). Angka: simpanan wajib Rp 50.000; pinjaman Rp 500.000 / 6 bulan
 * dengan angsuran pertama Rp 83.400 + bunga Rp 5.000 = Rp 88.400; kredit Rp 64.000 / 2 bulan dengan jasa 1%:
 * angsuran Rp 32.000 + Rp 640 = Rp 32.640.
 */
beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    config([
        'koperasi.savings_loan.mandatory_monthly' => 50000,
        'koperasi.savings_loan.interest_rate_bp' => 100,
        'koperasi.savings_loan.min_amount' => 500000,
        'koperasi.savings_loan.plafon_base' => 500000,
        'koperasi.savings_loan.tenors' => [6, 12],
        'koperasi.savings_loan.principal_rounding' => 100,
        'koperasi.store_credit.default_limit' => 1000000,
        'koperasi.store_credit.tenors' => [1, 2, 3],
        'koperasi.store_credit.service_rate_bp' => 100,
    ]);
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    openShiftFor($this->kasir);
});

function deductionCredit(Member $member, int $amount = 64000, int $tenor = 2): StoreCredit
{
    $kasir = test()->kasir;
    $product = productWithStock(5, ['purchase_price' => 1000, 'selling_price' => $amount]);
    $bill = test()->actingAs($kasir)->postJson('/api/v1/pos-bills', ['amount' => $amount, 'type' => 'credit'])->assertCreated()->json('data');
    test()->actingAs($member->user)->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790', 'tenor' => $tenor])->assertOk();
    test()->actingAs($kasir);
    $saleId = postSale([
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
        'payments' => [['method' => 'credit', 'amount' => $amount, 'pos_bill_id' => $bill['id']]],
    ])->assertCreated()->json('data.id');

    return StoreCredit::query()->where('sale_id', $saleId)->sole();
}

function deductionLoan(Member $member): Loan
{
    $service = app(LoanService::class);
    [$loan] = $service->apply($member, 500000, 6, 'Uji potong gaji', (string) Str::uuid());

    return $service->approve($loan, DisbursementMethod::Transfer, null, test()->admin);
}

/**
 * @param  list<array{0: Member, 1: int|string}>  $rows  anggota dan nominal terpotong
 */
function uploadDeductionRealization(int $postingId, array $rows): TestResponse
{
    $lines = ['periode;no_anggota;nama;terpotong;keterangan'];
    foreach ($rows as [$member, $amount]) {
        $lines[] = implode(';', ['2026-12', $member->member_number, $member->name, $amount, '']);
    }

    return test()->post("/api/v1/savings-loan-postings/{$postingId}/realization", [
        'file' => UploadedFile::fake()->createWithContent('realisasi.csv', "\xEF\xBB\xBF".implode("\n", $lines)."\n"),
    ], ['Accept' => 'application/json']);
}

function postDeduction(int $postingId, int $controlTotal): TestResponse
{
    return test()->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/savings-loan-postings/{$postingId}/post", ['control_total' => $controlTotal]);
}

function payCreditCash(StoreCredit $credit, string $key): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key)->postJson("/api/v1/store-credits/{$credit->id}/installments/pay");
}

it('memotong angsuran kredit setelah simpanan wajib dan angsuran pinjaman, dan menjadikan yang gagal sebagai tunggakan', function () {
    $full = memberWithBalance(0);
    $loanOnly = memberWithBalance(0);
    $short = memberWithBalance(0);
    $loan = deductionLoan($full);
    $loanShort = deductionLoan($loanOnly);
    $creditFull = deductionCredit($full);
    $creditLoanShort = deductionCredit($loanOnly);
    $creditShort = deductionCredit($short);

    $this->actingAs($this->admin);
    $id = $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])
        ->assertCreated()
        ->assertJsonPath('data.deduction.member_count', 3)
        ->assertJsonPath('data.deduction.installment_count', 2)
        ->assertJsonPath('data.deduction.credit_installment_count', 3)
        ->assertJsonPath('data.deduction.credit_total', 97920)
        ->assertJsonPath('data.deduction.total', 150000 + 176800 + 97920)
        ->json('data.id');

    $body = substr((string) $this->get("/api/v1/savings-loan-postings/{$id}/deduction-list.csv")->assertOk()->getContent(), 3);
    $list = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim($body)) ?: []);
    expect($list[0])->toBe(['periode', 'no_anggota', 'nama', 'unit_kerja', 'simpanan_wajib', 'angsuran', 'kredit_belanja', 'total_potong'])
        ->and(collect($list)->firstWhere(1, $full->member_number))->toBe(['2026-12', $full->member_number, $full->name, $full->workUnit->name, '50000', '88400', '32640', '171040']);

    // Pinjaman tidak tertutup, tetapi angsuran kredit yang lebih kecil masih tertutup; anggota ketiga hanya terpotong wajib.
    uploadDeductionRealization($id, [[$full, 171040], [$loanOnly, 82640], [$short, 50000]])
        ->assertOk()
        ->assertJsonPath('data.realization.installments', 88400)
        ->assertJsonPath('data.realization.credits', 65280)
        ->assertJsonPath('data.realization.failed_member_count', 2);

    $items = collect($this->getJson("/api/v1/savings-loan-postings/{$id}/items")->assertOk()->json('data'))->keyBy('member.id');
    expect($items[$loanOnly->id]['status'])->toBe('partial')
        ->and($items[$loanOnly->id]['installments'][0]['outcome'])->toBe('failed')
        ->and($items[$loanOnly->id]['credit_installments'][0])->toMatchArray(['credit_number' => $creditLoanShort->number, 'installment_number' => 1, 'amount' => 32640, 'outcome' => 'paid'])
        ->and($items[$short->id]['credit_installments'][0]['outcome'])->toBe('failed')
        ->and($items[$short->id]['credits_posted'])->toBe(0);

    postDeduction($id, 303680)->assertOk()->assertJsonPath('data.realization.credits', 65280);

    foreach ([$creditFull, $creditLoanShort] as $credit) {
        $credit->refresh()->load('installments');
        expect($credit->principal_paid)->toBe(32000)
            ->and($credit->status->value)->toBe('active')
            ->and($credit->installments[0]->paid_at)->not->toBeNull();
    }
    $payment = StoreCreditPayment::query()->where('store_credit_id', $creditFull->id)->sole();
    expect($payment->type->value)->toBe('payroll_deduction')
        ->and($payment->total())->toBe(32640)
        ->and($payment->savings_loan_posting_id)->toBe($id)
        ->and($payment->description)->toBe('Potong gaji Desember 2026 (angsuran ke-1)')
        ->and($loan->refresh()->principal_paid)->toBe(83400)
        ->and($loanShort->refresh()->principal_paid)->toBe(0);

    $this->getJson("/api/v1/store-credits/{$creditShort->id}")
        ->assertOk()
        ->assertJsonPath('data.installments.0.is_overdue', true)
        ->assertJsonPath('data.installments.0.deduction_failure', 'Gaji tidak mencukupi untuk angsuran kredit belanja')
        ->assertJsonPath('data.payments', []);
    $this->getJson('/api/v1/store-credits?overdue=true')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $creditShort->id);
    $this->getJson("/api/v1/store-credits/{$creditFull->id}")
        ->assertJsonPath('data.principal_paid', 32000)
        ->assertJsonPath('data.payments.0.type', 'payroll_deduction')
        ->assertJsonPath('data.payments.0.installment_numbers', [1]);

    $this->actingAs($short->user)->getJson('/api/v1/me/store-credit')->assertJsonPath('data.has_overdue', true);
    $bill = $this->actingAs($this->kasir)->postJson('/api/v1/pos-bills', ['amount' => 16000, 'type' => 'credit'])->assertCreated()->json('data');
    $this->actingAs($short->user)->postJson("/api/v1/me/pos-bills/{$bill['code']}/authorize", ['pin' => '135790', 'tenor' => 1])
        ->assertUnprocessable()->assertJsonPath('code', 'STORE_CREDIT_OVERDUE');
});

it('menerima angsuran kredit tunai, idempoten, sampai kredit lunas', function () {
    $member = memberWithBalance(0);
    $credit = deductionCredit($member);
    $this->actingAs($this->admin);

    $first = payCreditCash($credit, 'tunai-kredit-1')
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'false')
        ->assertJsonPath('data.type', 'cash_installment')
        ->assertJsonPath('data.amount', 32640)
        ->assertJsonPath('data.installment_numbers', [1])
        ->json('data.id');
    payCreditCash($credit, 'tunai-kredit-1')->assertOk()->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first);
    $this->getJson("/api/v1/store-credits/{$credit->id}")->assertJsonPath('data.status', 'active')->assertJsonPath('data.outstanding', 32640);

    payCreditCash($credit, 'tunai-kredit-2')->assertCreated()->assertJsonPath('data.installment_numbers', [2]);
    $this->getJson("/api/v1/store-credits/{$credit->id}")
        ->assertJsonPath('data.status', 'paid_off')
        ->assertJsonPath('data.principal_paid', 64000)
        ->assertJsonPath('data.outstanding', 0)
        ->assertJsonCount(2, 'data.payments');
    expect($credit->refresh()->paid_off_at)->not->toBeNull();

    payCreditCash($credit, 'tunai-kredit-3')->assertConflict()->assertJsonPath('code', 'STORE_CREDIT_INVALID_STATUS');
    $other = deductionCredit(memberWithBalance(0));
    $this->actingAs($this->admin);
    payCreditCash($other, 'tunai-kredit-1')->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_KEY_REUSED');
    $this->withHeader('Idempotency-Key', '')->postJson("/api/v1/store-credits/{$other->id}/installments/pay")->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

    expect(AuditLog::query()->where('action', 'store_credit.installment_paid')->count())->toBe(2);
    $this->actingAs($member->user)->getJson('/api/v1/me/store-credit')->assertJsonPath('data.used', 0);
    $this->getJson("/api/v1/me/store-credits/{$credit->id}")->assertJsonPath('data.status', 'paid_off')->assertJsonCount(2, 'data.payments');
    $this->actingAs($this->kasir);
    payCreditCash($other, 'tunai-kasir')->assertForbidden();
});

it('menolak void penjualan berkredit yang angsurannya sudah dibayar', function () {
    $credit = deductionCredit(memberWithBalance(0));
    $this->actingAs($this->admin);
    payCreditCash($credit, 'tunai-void')->assertCreated();

    $this->actingAs($this->kasir);
    reverseSale(Sale::query()->findOrFail($credit->sale_id), 'void', ['reason' => 'Salah input barang', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])
        ->assertConflict()
        ->assertJsonPath('code', 'STORE_CREDIT_HAS_PAYMENTS');
    expect($credit->refresh()->status->value)->toBe('active')
        ->and(Sale::query()->findOrFail($credit->sale_id)->status->value)->toBe('completed');
});

it('melewati kredit yang dibatalkan sejak daftar dibuat dan menolak posting bila kredit dibayar tunai setelah realisasi', function () {
    $voided = memberWithBalance(0);
    $paidCash = memberWithBalance(0);
    $voidedCredit = deductionCredit($voided);
    $cashCredit = deductionCredit($paidCash);

    $this->actingAs($this->admin);
    $id = $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])->assertCreated()->assertJsonPath('data.deduction.credit_total', 65280)->json('data.id');

    $this->actingAs($this->kasir);
    reverseSale(Sale::query()->findOrFail($voidedCredit->sale_id), 'void', ['reason' => 'Pembeli batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'password']])->assertOk();

    $this->actingAs($this->admin);
    uploadDeductionRealization($id, [[$voided, 82640], [$paidCash, 82640]])
        ->assertOk()
        ->assertJsonPath('data.realization.credits', 32640)
        ->assertJsonPath('data.realization.unallocated', 32640);
    $items = collect($this->getJson("/api/v1/savings-loan-postings/{$id}/items")->json('data'))->keyBy('member.id');
    expect($items[$voided->id]['credit_installments'][0]['outcome'])->toBe('skipped')
        ->and($items[$voided->id]['unallocated'])->toBe(32640);

    payCreditCash($cashCredit, 'tunai-sebelum-posting')->assertCreated();
    postDeduction($id, 165280)->assertConflict()->assertJsonPath('code', 'IMPORT_STALE');

    uploadDeductionRealization($id, [[$voided, 82640], [$paidCash, 82640]])->assertOk()->assertJsonPath('data.realization.credits', 0);
    postDeduction($id, 165280)->assertOk();
    expect($voidedCredit->refresh()->status->value)->toBe('cancelled')
        ->and(StoreCreditPayment::query()->where('store_credit_id', $voidedCredit->id)->exists())->toBeFalse()
        ->and(StoreCreditPayment::query()->where('store_credit_id', $cashCredit->id)->count())->toBe(1);
});
