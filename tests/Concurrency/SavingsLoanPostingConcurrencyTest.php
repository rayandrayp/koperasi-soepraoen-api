<?php

use App\Enums\DisbursementMethod;
use App\Enums\Role;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\SavingsLoanPosting;
use App\Models\SavingsTransaction;
use App\Models\User;
use App\Services\LoanService;
use App\Services\SavingsLoanPostingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Pool;
use Illuminate\Support\Facades\Process;

/**
 * @param  list<list<string>>  $argsPerProcess
 * @return list<array{ok: int, rejected: int, code: string|null}>
 */
function runPostingProcesses(array $argsPerProcess): array
{
    $connection = config('database.connections.mysql');
    $env = [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => $connection['host'],
        'DB_PORT' => (string) $connection['port'],
        'DB_DATABASE' => $connection['database'],
        'DB_USERNAME' => $connection['username'],
        'DB_PASSWORD' => (string) $connection['password'],
    ];
    $script = base_path('tests/Concurrency/scripts/savings_loan_posting_operations.php');

    $results = Process::pool(function (Pool $pool) use ($argsPerProcess, $env, $script) {
        foreach ($argsPerProcess as $i => $args) {
            $pool->as("proses-{$i}")->env($env)->command([PHP_BINARY, $script, ...$args]);
        }
    })->start()->wait();

    $outputs = [];
    foreach ($results as $name => $result) {
        expect($result->successful())->toBeTrue("{$name} gagal: ".$result->errorOutput());
        $outputs[] = json_decode($result->output(), true);
    }

    return $outputs;
}

/**
 * Daftar potongan bulan berjalan untuk satu anggota berpinjaman, realisasi terpotong penuh.
 *
 * @return array{0: SavingsLoanPosting, 1: Loan, 2: User}
 */
function reconciledPosting(): array
{
    $admin = userWithRole(Role::Admin);
    $member = memberWithSavings(1000000);
    $loans = app(LoanService::class);
    [$loan] = $loans->apply($member, 1200000, 12, 'Uji konkurensi', 'pengajuan-posting-1');
    $loans->approve($loan, DisbursementMethod::Cash, null, $admin);

    $period = $loan->installments()->orderBy('number')->value('period');
    $postings = app(SavingsLoanPostingService::class);
    $posting = $postings->create($period, $admin);
    $csv = "periode,no_anggota,terpotong\n{$period},{$member->member_number},162000\n";
    $postings->reconcile($posting, UploadedFile::fake()->createWithContent('realisasi.csv', $csv), $admin);

    return [$posting, $loan, $admin];
}

it('posting bersamaan untuk periode yang sama hanya mencatat sekali', function () {
    [$posting, $loan, $admin] = reconciledPosting();

    $outputs = runPostingProcesses(array_map(fn (int $i) => ['post', (string) $posting->id, (string) $admin->id, "posting-{$i}", '162000'], range(1, 4)));

    expect(array_sum(array_column($outputs, 'ok')))->toBe(1)
        ->and(array_sum(array_column($outputs, 'rejected')))->toBe(3)
        ->and(SavingsTransaction::query()->where('kind', 'wajib')->count())->toBe(1)
        ->and(LoanPayment::query()->where('loan_id', $loan->id)->count())->toBe(1)
        ->and($loan->refresh()->principal_paid)->toBe(100000);

    $this->artisan('savings-loan:check')->assertSuccessful();
});

it('posting dan bayar angsuran tunai bersamaan tidak membayar angsuran yang sama dua kali', function () {
    [$posting, $loan, $admin] = reconciledPosting();

    $outputs = runPostingProcesses([
        ['post', (string) $posting->id, (string) $admin->id, 'posting-1', '162000'],
        ['pay', (string) $loan->id, (string) $admin->id, 'bayar-1'],
    ]);

    // Bayar tunai selalu berhasil (angsuran tertua yang belum dibayar). Posting berhasil bila menang
    // lebih dulu; bila kalah, angsurannya sudah dibayar dan posting ditolak IMPORT_STALE.
    expect($outputs[1]['ok'])->toBe(1);
    $posted = $outputs[0]['ok'] === 1;
    if (! $posted) {
        expect($outputs[0]['code'])->toBe('IMPORT_STALE');
    }

    $payments = LoanPayment::query()->where('loan_id', $loan->id)->get();
    expect($payments)->toHaveCount($posted ? 2 : 1)
        ->and($loan->refresh()->principal_paid)->toBe($posted ? 200000 : 100000)
        ->and($loan->installments()->whereNotNull('paid_at')->count())->toBe($posted ? 2 : 1)
        ->and(SavingsTransaction::query()->where('kind', 'wajib')->count())->toBe($posted ? 1 : 0);

    $this->artisan('savings-loan:check')->assertSuccessful();
});
