<?php

use App\Enums\Role;
use App\Models\ImportBatch;
use App\Models\Member;
use App\Models\StoreCredit;
use App\Models\StoreCreditPayment;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Impor kredit belanja lama dan laporan kredit (KB3). Kredit impor Budi: Rp 600.000 / 6 bulan, jasa 1% (Rp 6.000 per
 * bulan), angsuran pertama 2026-09, 2 terbayar: angsuran 2026-11 menunggak (batas tunggakan 2026-12).
 */
const OPENING_CREDITS_HEADER = "no_anggota,no_kredit_lama,tanggal_kredit,nominal,tenor,jasa_persen,periode_angsuran_pertama,angsuran_terbayar,sisa_pokok\n";

beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    config([
        'koperasi.savings_loan.mandatory_monthly' => 50000,
        'koperasi.savings_loan.principal_rounding' => 100,
        'koperasi.store_credit.default_limit' => 1000000,
        'koperasi.store_credit.tenors' => [1, 2, 3],
        'koperasi.store_credit.service_rate_bp' => 100,
    ]);
    $this->admin = userWithRole(Role::Admin);
    $this->kasir = userWithRole(Role::Kasir);
    openShiftFor($this->kasir);
    $this->budi = memberWithBalance(0, '135790', ['member_number' => 'SPR-0001', 'name' => 'Budi']);
    $this->dewi = memberWithBalance(0, '135790', ['member_number' => 'SPR-0002', 'name' => 'Dewi']);
    $this->actingAs($this->admin);
});

function uploadOpeningCredits(string $csv): ImportBatch
{
    $id = test()->post('/api/v1/imports/opening-store-credits', ['file' => UploadedFile::fake()->createWithContent('kredit.csv', OPENING_CREDITS_HEADER.$csv)], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('data.id');

    return ImportBatch::query()->findOrFail($id);
}

function importOpeningCredits(): void
{
    $batch = uploadOpeningCredits(implode("\n", [
        'SPR-0001,PKD-001,2026-09-05,"Rp 600.000",6,1,2026-09,2,400000',
        'spr-0002,,2026-11-20,300000,3,"1,5",2027-01,0,300000',
    ]));
    expect($batch->valid_rows)->toBe(2)->and($batch->total_amount)->toBe(700000);
    test()->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 700000])->assertOk()->assertJsonPath('data.status', 'committed');
}

function cashierCredit(Member $member, int $amount = 64000, int $tenor = 2): StoreCredit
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

function payCreditInstallment(StoreCredit $credit, string $key): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key)->postJson("/api/v1/store-credits/{$credit->id}/installments/pay");
}

it('mengimpor kredit belanja lama dengan angsuran terbayar sebagai pembayaran migrasi', function () {
    importOpeningCredits();

    $budi = StoreCredit::query()->where('member_id', $this->budi->id)->sole();
    expect($budi->legacy_number)->toBe('PKD-001')
        ->and($budi->sale_id)->toBeNull()
        ->and($budi->principal_paid)->toBe(200000)
        ->and($budi->total_service)->toBe(36000)
        ->and($budi->created_at->toDateString())->toBe('2026-09-04');
    $payment = StoreCreditPayment::query()->where('store_credit_id', $budi->id)->sole();
    expect($payment->type->value)->toBe('migration')
        ->and($payment->total())->toBe(212000)
        ->and($payment->description)->toBe('2 angsuran terbayar di PUSKOPAD');

    $this->getJson("/api/v1/store-credits/{$budi->id}")
        ->assertOk()
        ->assertJsonPath('data.sale', null)
        ->assertJsonPath('data.legacy_number', 'PKD-001')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.installments.2.period', '2026-11')
        ->assertJsonPath('data.installments.2.is_overdue', true)
        ->assertJsonPath('data.installments.3.is_overdue', false)
        ->assertJsonPath('data.payments.0.type', 'migration')
        ->assertJsonPath('data.payments.0.installment_numbers', [1, 2]);
    $dewi = StoreCredit::query()->where('member_id', $this->dewi->id)->with('installments')->sole();
    expect($dewi->service_rate_bp)->toBe(150)
        ->and($dewi->installments->pluck('service')->all())->toBe([4500, 4500, 4500])
        ->and($dewi->installments[0]->period)->toBe('2027-01');

    // Tunggakan lama menahan kredit baru; angsuran Desember ikut daftar potongan.
    $this->getJson("/api/v1/members/{$this->budi->id}/store-credit")->assertJsonPath('data.has_overdue', true)->assertJsonPath('data.used', 400000);
    $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])
        ->assertCreated()
        ->assertJsonPath('data.deduction.credit_installment_count', 1)
        ->assertJsonPath('data.deduction.credit_total', 106000);

    $again = uploadOpeningCredits('SPR-0001,PKD-001,2026-09-05,600000,6,1,2026-09,2,400000');
    expect($again->invalid_rows)->toBe(1);
    $this->getJson("/api/v1/imports/{$again->id}/rows?is_valid=0")->assertJsonPath('data.0.errors', ['Nomor kredit lama PKD-001 sudah pernah diimpor.']);
});

it('mendeteksi baris kredit lama yang bermasalah', function () {
    $batch = uploadOpeningCredits(implode("\n", [
        'SPR-9999,PKD-010,2026-09-05,600000,6,1,2026-09,2,400000',
        'SPR-0001,PKD-011,2026-09-05,600000,6,1,2026-09,6,100000',
        'SPR-0001,PKD-012,2026-09-05,600000,6,1,2026-09,0,500000',
        'SPR-0002,PKD-013,2026-09-05,600000,61,1,2026-09,0,600000',
        'SPR-0002,PKD-014,2026-12-12,600000,6,1,2026-12,0,600000',
        'SPR-0002,PKD-015,2026-09-05,600000,6,1,Sep-26,0,600000',
        'SPR-0001,PKD-016,2026-09-05,100000,6,1,2026-09,0,100000',
        'SPR-0002,PKD-016,2026-09-05,100000,6,1,2026-09,0,100000',
    ]));

    expect($batch->valid_rows)->toBe(0);
    $errors = collect($this->getJson("/api/v1/imports/{$batch->id}/rows?is_valid=0&per_page=100")->json('data'))->pluck('errors');
    expect($errors->flatten()->all())->toContain(
        'Nomor anggota SPR-9999 tidak dikenal.',
        'Angsuran terbayar harus kurang dari tenor; kredit yang sudah lunas tidak perlu dimigrasi.',
        'Belum ada angsuran terbayar, jadi sisa pokok harus sama dengan nominal.',
        'Tenor maksimal 60.',
        'Tanggal kredit tidak boleh melewati 2026-12-11.',
        'Periode angsuran pertama harus berformat YYYY-MM.',
        'Nomor kredit lama PKD-016 muncul lebih dari sekali di berkas.',
    );

    $this->postJson("/api/v1/imports/{$batch->id}/commit", ['control_total' => 0])->assertUnprocessable();
    expect(StoreCredit::query()->count())->toBe(0);
});

it('menyusun laporan limit, angsuran macet, dan pelanggan kredit', function () {
    importOpeningCredits();
    $siti = memberWithBalance(0, '135790', ['member_number' => 'SPR-0003', 'name' => 'Siti']);
    $lunas = cashierCredit($siti, 64000, 2);
    payCreditInstallment($lunas, 'laporan-tunai-1')->assertCreated();
    payCreditInstallment($lunas, 'laporan-tunai-2')->assertCreated();
    $this->budi->update(['credit_limit' => 300000]);

    $limits = $this->getJson('/api/v1/reports/store-credit-limits')->assertOk();
    $byNumber = collect($limits->json('data'))->keyBy('member.member_number');
    expect($byNumber['SPR-0001'])->toMatchArray(['limit' => 300000, 'limit_source' => 'member', 'used' => 400000, 'available' => 0])
        ->and($byNumber['SPR-0002'])->toMatchArray(['limit' => 1000000, 'limit_source' => 'default', 'used' => 300000, 'available' => 700000])
        ->and($byNumber['SPR-0003'])->toMatchArray(['used' => 0, 'available' => 1000000]);
    $limits->assertJsonPath('totals.used', 700000);
    $this->getJson('/api/v1/reports/store-credit-limits?with_credit=true')->assertJsonPath('meta.total', 2);
    $this->getJson('/api/v1/reports/store-credit-limits?q=SPR-0002')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.member.name', 'Dewi');

    $this->getJson('/api/v1/reports/store-credit-overdue')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('cutoff', '2026-12')
        ->assertJsonPath('data.0.member.member_number', 'SPR-0001')
        ->assertJsonPath('data.0.credit.legacy_number', 'PKD-001')
        ->assertJsonPath('data.0.credit.credited_on', '2026-09-05')
        ->assertJsonPath('data.0.remaining', ['principal' => 400000, 'service' => 24000, 'total' => 424000])
        ->assertJsonPath('data.0.installment', ['number' => 3, 'period' => '2026-11', 'principal' => 100000, 'service' => 6000, 'total' => 106000, 'deduction_failure' => null])
        ->assertJsonPath('totals.total', 106000)
        ->assertJsonPath('totals.remaining_total', 424000);

    $customers = collect($this->getJson('/api/v1/reports/store-credit-customers')->assertOk()->json('data'))->keyBy('member.member_number');
    expect($customers['SPR-0001'])->toMatchArray(['credits' => 1, 'debt' => 424000, 'overdue' => 106000, 'status' => 'overdue'])
        ->and($customers['SPR-0002'])->toMatchArray(['credits' => 1, 'debt' => 313500, 'overdue' => 0, 'status' => 'current'])
        ->and($customers['SPR-0003'])->toMatchArray(['credits' => 1, 'debt' => 0, 'status' => 'paid_off']);
    $this->getJson('/api/v1/reports/store-credit-customers?status=paid_off')->assertJsonPath('meta.total', 1)->assertJsonPath('totals.debt', 0);
    $this->getJson('/api/v1/reports/store-credit-customers?status=lain')->assertUnprocessable();

    $overdueCsv = csvRows($this->get('/api/v1/reports/store-credit-overdue?format=csv')->assertOk());
    expect($overdueCsv[0])->toBe(['nama', 'nrp', 'no_transaksi', 'tgl_kredit', 'sisa_pokok', 'sisa_jasa', 'sisa_total', 'bulan_menunggak', 'tunggakan_pokok', 'tunggakan_jasa', 'tunggakan_total', 'no_kredit', 'angsuran_ke', 'alasan_gagal'])
        ->and(array_slice($overdueCsv[1], 0, 11))->toBe(['Budi', 'SPR-0001', 'PKD-001', '2026-09-05', '400000', '24000', '424000', '2026-11', '100000', '6000', '106000']);
    expect(csvRows($this->get('/api/v1/reports/store-credit-limits?format=csv')->assertOk())[0])
        ->toBe(['nrp_nip', 'nama', 'pangkat', 'satker', 'batas_kredit', 'terpakai', 'sisa_limit', 'asal_limit']);
    expect(csvRows($this->get('/api/v1/reports/store-credit-customers?format=csv')->assertOk())[0])
        ->toBe(['nama', 'nrp', 'jumlah_transaksi', 'sisa_hutang', 'tunggakan', 'status']);

    foreach (['store-credit-limits', 'store-credit-overdue', 'store-credit-customers'] as $report) {
        expect(substr((string) $this->get("/api/v1/reports/{$report}?format=pdf")->assertOk()->getContent(), 0, 5))->toBe('%PDF-');
        $this->get("/api/v1/reports/{$report}?format=xlsx")->assertOk();
    }

    $this->actingAs($this->kasir)->getJson('/api/v1/reports/store-credit-overdue')->assertForbidden();
});

it('mencetak kartu angsuran dan kwitansi pembayaran kredit', function () {
    $credit = cashierCredit($this->budi, 64000, 2);
    $first = payCreditInstallment($credit, 'kartu-tunai-1')->assertCreated()->json('data.id');

    $this->getJson("/api/v1/store-credit-payments/{$first}/receipt")
        ->assertOk()
        ->assertJsonPath('data.type', 'cash_installment')
        ->assertJsonPath('data.officer_name', $this->admin->name)
        ->assertJsonPath('data.member.member_number', 'SPR-0001')
        ->assertJsonPath('data.credit.number', $credit->number)
        ->assertJsonPath('data.installments.0.number', 1)
        ->assertJsonPath('data.total', 32640)
        ->assertJsonPath('data.remaining', ['installments' => 1, 'principal' => 32000, 'service' => 640, 'total' => 32640]);
    $second = payCreditInstallment($credit, 'kartu-tunai-2')->assertCreated()->json('data.id');
    $this->getJson("/api/v1/store-credit-payments/{$second}/receipt")->assertJsonPath('data.remaining.total', 0);
    // Kwitansi lama tetap menunjukkan sisa saat itu.
    $this->getJson("/api/v1/store-credit-payments/{$first}/receipt")->assertJsonPath('data.remaining.total', 32640);

    $rows = csvRows($this->get("/api/v1/store-credits/{$credit->id}/card?format=csv")->assertOk());
    expect($rows[0])->toBe(['angsuran_ke', 'periode', 'pokok', 'jasa', 'total', 'tanggal_bayar', 'cara_bayar', 'keterangan'])
        ->and(count($rows))->toBe(3)
        ->and(array_slice($rows[1], 2, 3))->toBe(['32000', '640', '32640'])
        ->and($rows[1][5])->toStartWith('2026-12-11');
    $this->get("/api/v1/store-credits/{$credit->id}/card?format=pdf")->assertOk()->assertDownload("Kartu Angsuran Kredit {$credit->number}.pdf");
    $this->get("/api/v1/store-credits/{$credit->id}/card?format=xlsx")->assertOk();
    $this->getJson("/api/v1/store-credits/{$credit->id}/card")->assertUnprocessable()->assertJsonValidationErrors('format');

    $this->actingAs($this->kasir);
    $this->getJson("/api/v1/store-credit-payments/{$first}/receipt")->assertForbidden();
    $this->get("/api/v1/store-credits/{$credit->id}/card?format=csv")->assertForbidden();
});

it('laporan transaksi dan laporan penjualan memuat pembayaran kredit belanja', function () {
    cashierCredit($this->budi);

    $this->getJson('/api/v1/reports/sales/transactions')->assertOk()
        ->assertJsonPath('data.0.total', 64000)
        ->assertJsonPath('data.0.payments', ['cash' => 0, 'qris' => 0, 'wallet' => 0, 'credit' => 64000]);

    $this->getJson('/api/v1/reports/sales')->assertOk()
        ->assertJsonPath('data.summary.total', 64000)
        ->assertJsonPath('data.by_payment_method.3', ['method' => 'credit', 'transactions' => 1, 'amount' => 64000]);

    $rows = csvRows($this->get('/api/v1/reports/sales/transactions?format=csv')->assertOk());
    expect(array_combine($rows[0], $rows[1])['kredit'])->toBe('64000');
});
