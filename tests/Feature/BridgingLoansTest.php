<?php

use App\Enums\BridgingScope;
use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Models\IntegrationAccessLog;
use App\Models\Loan;
use App\Models\Member;
use App\Models\SavingsLoanPosting;
use App\Services\LoanService;
use Database\Seeders\BridgingSandboxSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Pinjaman Rp 500.000 / 6 bulan, bunga 1%: angsuran Rp 83.400 + Rp 5.000 (terakhir Rp 83.000 + Rp 5.000).
 */
beforeEach(function () {
    $this->travelTo('2026-12-11 03:00:00');
    config([
        'koperasi.bridging.enabled' => true,
        'koperasi.bridging.environment' => 'sandbox',
        'koperasi.savings_loan.mandatory_monthly' => 50000,
        'koperasi.savings_loan.interest_rate_bp' => 100,
        'koperasi.savings_loan.admin_fee_bp' => 100,
        'koperasi.savings_loan.min_amount' => 500000,
        'koperasi.savings_loan.plafon_base' => 500000,
        'koperasi.savings_loan.tenors' => [6, 12],
        'koperasi.savings_loan.principal_rounding' => 100,
    ]);
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->token = integrationToken(integrationClient(), [BridgingScope::Loans, BridgingScope::Deductions]);
});

function bridgingLoan(Member $member): Loan
{
    $service = app(LoanService::class);
    [$loan] = $service->apply($member, 500000, 6, 'Uji bridging', (string) Str::uuid());

    return $service->approve($loan, DisbursementMethod::Transfer, 'TRF-1', test()->admin);
}

/**
 * @return list<mixed> semua baris dari seluruh halaman
 */
function bridgingPages(string $token, string $path, array $query, ?callable $afterFirst = null): array
{
    $rows = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = test()->withToken($token)
            ->getJson("/api/bridging/v1/{$path}?".http_build_query([...$query, ...($cursor === null ? [] : ['cursor' => $cursor])]))
            ->assertOk();
        $rows = [...$rows, ...$response->json('data')];
        $cursor = $response->json('meta.next_cursor');
        if (++$pages === 1 && $afterFirst !== null) {
            $afterFirst();
        }
    } while ($cursor !== null && $pages < 20);

    return $rows;
}

it('mengirim pinjaman cair beserta sisa pokok, jadwal, dan pembayarannya', function () {
    $budi = memberWithSavings(0, ['member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001']);
    $dewi = memberWithSavings(0, ['member_number' => 'SPR-0002']);
    $loan = bridgingLoan($budi);
    app(LoanService::class)->apply($dewi, 500000, 6, 'Masih diajukan', (string) Str::uuid());

    $this->travelTo('2026-12-12 03:00:00');
    [$payment] = app(LoanService::class)->payInstallment($loan, $this->admin, 'bridging-tunai-1');
    $this->travelTo('2026-12-22 03:00:00');

    $this->withToken($this->token)->getJson('/api/bridging/v1/loans')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.server_time', '2026-12-22T02:55:00Z')
        ->assertJsonPath('data.0', [
            'id' => $loan->id,
            'number' => $loan->number,
            'legacy_number' => null,
            'member_id' => $budi->id,
            'member_number' => 'SPR-0001',
            'usipa_customer_id' => 'PLG001',
            'amount' => 500000,
            'tenor' => 6,
            'interest_rate_bp' => 100,
            'admin_fee' => 5000,
            'insurance_fee' => 0,
            'usipa_payment_type' => 'PG',
            'status' => 'active',
            'total_interest' => 30000,
            'principal_paid' => 83400,
            'interest_paid' => 5000,
            'remaining_principal' => 416600,
            'remaining_interest' => 25000,
            'installments_paid' => 1,
            'submitted_at' => '2026-12-11T03:00:00Z',
            'disbursed_at' => '2026-12-11T03:00:00Z',
            'paid_off_at' => null,
            'updated_at' => '2026-12-12T03:00:00Z',
        ]);
    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?updated_since=2026-12-12T03:00:01Z')->assertJsonCount(0, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?status=paid_off')->assertJsonCount(0, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?status=submitted')->assertUnprocessable();

    $this->withToken($this->token)->getJson("/api/bridging/v1/loans/{$loan->number}/installments")
        ->assertOk()
        ->assertJsonCount(6, 'data')
        ->assertJsonPath('meta.overdue_cutoff', '2026-12')
        ->assertJsonPath('data.0', ['number' => 1, 'period' => '2026-12', 'principal' => 83400, 'interest' => 5000, 'total' => 88400, 'paid_at' => '2026-12-12T03:00:00Z', 'payment_id' => $payment->id, 'payment_type' => 'cash_installment', 'is_overdue' => false, 'deduction_failure' => null])
        ->assertJsonPath('data.5.principal', 83000)
        ->assertJsonPath('data.5.paid_at', null);
    $submitted = Loan::query()->where('member_id', $dewi->id)->sole();
    $this->withToken($this->token)->getJson("/api/bridging/v1/loans/{$submitted->number}/installments")->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    $this->withToken($this->token)->getJson('/api/bridging/v1/loan-payments')
        ->assertOk()
        ->assertJsonPath('meta.server_time', '2026-12-22T02:55:00Z')
        ->assertJsonPath('data.0', [
            'id' => $payment->id,
            'loan_number' => $loan->number,
            'member_id' => $budi->id,
            'member_number' => 'SPR-0001',
            'usipa_customer_id' => 'PLG001',
            'type' => 'cash_installment',
            'principal' => 83400,
            'interest' => 5000,
            'total' => 88400,
            'installment_numbers' => [1],
            'description' => $payment->description,
            'created_at' => '2026-12-12T03:00:00Z',
        ]);
});

it('tidak melewatkan pinjaman dan pembayaran yang berubah di tengah sinkron', function () {
    $loans = collect(range(1, 3))->map(fn (int $i) => bridgingLoan(memberWithSavings(0, ['member_number' => "SPR-000{$i}"])));
    $this->travelTo('2026-12-12 03:00:00');
    app(LoanService::class)->payInstallment($loans[0], $this->admin, 'bridging-sinkron-1');
    $this->travelTo('2026-12-22 03:00:00');

    // Pinjaman pertama dibayar lagi sesudah halaman pertama: pindah ke ujung urutan dan terambil lagi.
    $seen = bridgingPages($this->token, 'loans', ['limit' => 1], function () use ($loans) {
        $this->travelTo('2026-12-22 03:05:00');
        app(LoanService::class)->payInstallment($loans[0], $this->admin, 'bridging-sinkron-2');
    });
    expect(collect($seen)->pluck('id')->unique()->sort()->values()->all())->toBe($loans->pluck('id')->sort()->values()->all())
        ->and(collect($seen)->last())->toMatchArray(['id' => $loans[0]->id, 'installments_paid' => 2]);

    $payments = bridgingPages($this->token, 'loan-payments', ['limit' => 1], function () use ($loans) {
        $this->travelTo('2026-12-22 03:06:00');
        app(LoanService::class)->payInstallment($loans[1], $this->admin, 'bridging-sinkron-3');
    });
    expect(count($payments))->toBe(3)
        ->and(collect($payments)->pluck('loan_number')->all())->toBe([$loans[0]->number, $loans[0]->number, $loans[1]->number]);
    $this->withToken($this->token)->getJson("/api/bridging/v1/loan-payments?loan_number={$loans[1]->number}")->assertJsonCount(1, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?cursor=rusak')->assertUnprocessable()->assertJsonValidationErrors('cursor');
});

it('mengambil pinjaman yang baru selesai disimpan sesudah sinkron walau bertanda waktu sebelumnya', function () {
    $loan = bridgingLoan(memberWithSavings(0));
    $this->travelTo('2026-12-22 03:00:00');
    $serverTime = $this->withToken($this->token)->getJson('/api/bridging/v1/loans')->json('meta.server_time');

    // Transaksi panjang (mis. posting potong gaji): updated_at 02:59, tetapi baru terlihat sesudah sinkron 03:00.
    $this->travelTo('2026-12-22 02:59:00');
    app(LoanService::class)->payInstallment($loan, $this->admin, 'bridging-terlambat');
    $this->travelTo('2026-12-22 03:10:00');

    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?updated_since='.$serverTime)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.installments_paid', 1);
});

it('mengirim daftar potongan sama dengan berkas daftar potongan dan menandai periode terbuka', function () {
    $budi = memberWithSavings(0, ['member_number' => 'SPR-0001']);
    $dewi = memberWithSavings(0, ['member_number' => 'SPR-0002']);
    $loanBudi = bridgingLoan($budi);
    bridgingLoan($dewi);

    $this->actingAs($this->admin);
    $id = $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])->assertCreated()->json('data.id');

    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-12')
        ->assertConflict()->assertJsonPath('code', 'PERIOD_NOT_CLOSED');
    $open = $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-12&include_open=1')
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'open')
        ->assertJsonPath('meta.realization', null)
        ->assertJsonPath('meta.totals', ['member_count' => 2, 'installment_count' => 2, 'credit_installment_count' => 0, 'wajib' => 100000, 'installments' => 176800, 'credits' => 0, 'total' => 276800])
        ->assertJsonPath('data.0.installments.0', ['loan_number' => $loanBudi->number, 'installment_number' => 1, 'period' => '2026-12', 'amount' => 88400, 'outcome' => null, 'failure_reason' => null])
        ->assertJsonPath('data.0.realization', null)
        ->json('data');

    $body = substr((string) $this->get("/api/v1/savings-loan-postings/{$id}/deduction-list.csv")->assertOk()->getContent(), 3);
    $csv = collect(preg_split('/\r?\n/', trim($body)) ?: [])->slice(1)->map(fn (string $line) => str_getcsv($line, ',', '"', ''))->keyBy(1);
    foreach ($open as $row) {
        expect([$row['wajib_amount'], $row['installment_amount'], $row['credit_amount'], $row['total_amount']])
            ->toBe(array_map('intval', array_slice($csv[$row['member_number']], 4, 4)));
    }

    $lines = ['periode;no_anggota;nama;terpotong;keterangan', "2026-12;SPR-0001;{$budi->name};138400;", "2026-12;SPR-0002;{$dewi->name};50000;Gaji kurang"];
    $this->post("/api/v1/savings-loan-postings/{$id}/realization", ['file' => UploadedFile::fake()->createWithContent('realisasi.csv', implode("\n", $lines)."\n")], ['Accept' => 'application/json'])->assertOk();
    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-12')->assertConflict();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/savings-loan-postings/{$id}/post", ['control_total' => 188400])->assertOk();

    $closed = $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-12&limit=1')
        ->assertOk()
        ->assertJsonPath('meta.period_status', 'closed')
        ->assertJsonPath('meta.realization', ['total' => 188400, 'wajib' => 100000, 'installments' => 88400, 'credits' => 0, 'unallocated' => 0, 'failed_member_count' => 1])
        ->assertJsonPath('data.0.member_number', 'SPR-0001')
        ->assertJsonPath('data.0.installments.0.outcome', 'paid')
        ->assertJsonPath('data.0.realization.status', 'full');
    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-12&cursor='.$closed->json('meta.next_cursor'))
        ->assertJsonPath('meta.has_more', false)
        ->assertJsonPath('data.0.member_number', 'SPR-0002')
        ->assertJsonPath('data.0.installments.0.outcome', 'failed')
        ->assertJsonPath('data.0.installments.0.failure_reason', 'Gaji kurang')
        ->assertJsonPath('data.0.realization', ['status' => 'partial', 'deducted' => 50000, 'note' => 'Gaji kurang', 'wajib_posted' => 50000, 'installments_posted' => 0, 'credits_posted' => 0, 'unallocated' => 0]);

    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-11&include_open=1')->assertNotFound();
    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions?period=2026-13')->assertUnprocessable()->assertJsonValidationErrors('period');
    $this->withToken($this->token)->getJson('/api/bridging/v1/deductions')->assertUnprocessable()->assertJsonValidationErrors('period');
});

it('mengirim angsuran semua pinjaman dan langsung menampilkan yang gagal potong gaji', function () {
    $budi = memberWithSavings(0, ['member_number' => 'SPR-0001']);
    $dewi = memberWithSavings(0, ['member_number' => 'SPR-0002', 'usipa_customer_id' => 'PLG002']);
    $loans = [bridgingLoan($budi), bridgingLoan($dewi)];
    $this->withToken($this->token)->getJson('/api/bridging/v1/loan-installments?overdue=1')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.overdue_cutoff', '2026-12');

    $this->travelTo('2026-12-22 03:00:00');
    $this->actingAs($this->admin);
    $id = $this->postJson('/api/v1/savings-loan-postings', ['period' => '2026-12'])->assertCreated()->json('data.id');
    $lines = ['periode;no_anggota;nama;terpotong;keterangan', "2026-12;SPR-0001;{$budi->name};138400;", "2026-12;SPR-0002;{$dewi->name};50000;Gaji kurang"];
    $this->post("/api/v1/savings-loan-postings/{$id}/realization", ['file' => UploadedFile::fake()->createWithContent('realisasi.csv', implode("\n", $lines)."\n")], ['Accept' => 'application/json'])->assertOk();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->postJson("/api/v1/savings-loan-postings/{$id}/post", ['control_total' => 188400])->assertOk();

    // Gagal potong tidak mengubah pinjamannya, jadi hanya terlihat di daftar angsuran.
    $this->withToken($this->token)->getJson('/api/bridging/v1/loans?updated_since=2026-12-22T00:00:00Z')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $loans[0]->id);
    $overdue = $this->withToken($this->token)->getJson('/api/bridging/v1/loan-installments?overdue=1')
        ->assertOk()
        ->assertJsonPath('meta', ['next_cursor' => null, 'has_more' => false, 'overdue_cutoff' => '2027-01', 'server_time' => '2026-12-22T03:00:00Z'])
        ->assertJsonPath('data', [[
            'id' => $loans[1]->installments()->where('number', 1)->value('id'), 'loan_number' => $loans[1]->number, 'loan_status' => 'active',
            'member_id' => $dewi->id, 'member_number' => 'SPR-0002', 'usipa_customer_id' => 'PLG002',
            'number' => 1, 'period' => '2026-12', 'principal' => 83400, 'interest' => 5000, 'total' => 88400, 'paid_at' => null, 'payment_id' => null, 'payment_type' => null,
            'is_overdue' => true, 'deduction_failure' => 'Gaji kurang',
        ]])->json('data');
    $report = $this->getJson('/api/v1/loans?overdue=1')->assertOk()->json('data');
    expect(collect($overdue)->groupBy('loan_number')->map->sum('total')->all())->toBe(collect($report)->pluck('overdue_amount', 'number')->all());

    $all = bridgingPages($this->token, 'loan-installments', ['limit' => 5]);
    expect(collect($all)->pluck('id')->unique())->toHaveCount(12);
    foreach ($loans as $loan) {
        $single = $this->withToken($this->token)->getJson("/api/bridging/v1/loans/{$loan->number}/installments")->json('data');
        $rows = collect($all)->where('loan_number', $loan->number)->sortBy('number')->values();
        expect($rows->map(fn (array $r) => array_intersect_key($r, $single[0]))->all())->toBe($single);
    }
    $this->withToken($this->token)->getJson("/api/bridging/v1/loan-installments?loan_number={$loans[0]->number}")->assertJsonCount(6, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/loan-installments?overdue=ya')->assertUnprocessable()->assertJsonValidationErrors('overdue');
});

it('mensyaratkan cakupan loans dan deductions dan mencatat jumlah baris', function () {
    bridgingLoan(memberWithSavings(0));
    $savingsOnly = integrationToken(integrationClient(name: 'Hanya simpanan'), [BridgingScope::Savings]);
    $loansOnly = integrationToken(integrationClient(name: 'Hanya pinjaman'), [BridgingScope::Loans]);

    foreach (['loans', 'loan-installments', 'loan-payments', 'deductions?period=2026-12'] as $path) {
        $this->withToken($savingsOnly)->getJson("/api/bridging/v1/{$path}")->assertForbidden()->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
    }
    $this->withToken($loansOnly)->getJson('/api/bridging/v1/deductions?period=2026-12')->assertForbidden();
    $this->withToken($loansOnly)->getJson('/api/bridging/v1/loans')->assertOk();

    expect(IntegrationAccessLog::query()->orderBy('id')->pluck('rows')->all())->toBe([null, null, null, null, null, 1]);
});

it('seeder sandbox membuat pinjaman, periode yang sudah diposting, dan periode terbuka', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $this->seed(BridgingSandboxSeeder::class);

    expect(now()->toDateTimeString())->toBe('2026-12-22 03:00:00')
        ->and(Loan::query()->where('status', 'active')->count())->toBe(5)
        ->and(Loan::query()->where('status', 'paid_off')->count())->toBe(1)
        ->and(SavingsLoanPosting::query()->orderBy('period')->get(['period', 'status'])->map(fn (SavingsLoanPosting $p) => [$p->period, $p->status->value])->all())
        ->toBe([['2026-11', 'posted'], ['2026-12', 'draft']]);
    $this->artisan('savings-loan:check')->assertSuccessful();

    $token = integrationToken(integrationClient(name: 'Sandbox penuh'), BridgingScope::cases());
    $rows = bridgingPages($token, 'deductions', ['period' => '2026-11']);
    expect(count($rows))->toBeGreaterThan(6)
        ->and(collect($rows)->flatMap(fn (array $row) => $row['installments'])->countBy('outcome')->all())->toBe(['paid' => 5, 'failed' => 1]);
    $this->withToken($token)->getJson('/api/bridging/v1/deductions?period=2026-12&include_open=1')->assertJsonPath('meta.period_status', 'open');
    expect(bridgingPages($token, 'loan-payments', []))->toHaveCount(5 + 5);
});
