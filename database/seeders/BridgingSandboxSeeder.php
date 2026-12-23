<?php

namespace Database\Seeders;

use App\Enums\DisbursementMethod;
use App\Enums\LoanStatus;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\PaymentMethod;
use App\Enums\PosBillType;
use App\Enums\Role;
use App\Enums\SaleReversalType;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Models\Member;
use App\Models\Product;
use App\Models\Rank;
use App\Models\Sale;
use App\Models\Satker;
use App\Models\SavingsLoanPosting;
use App\Models\StoreCredit;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkUnit;
use App\Services\CashShiftService;
use App\Services\LoanCalculator;
use App\Services\LoanService;
use App\Services\MemberService;
use App\Services\PosBillService;
use App\Services\PurchaseService;
use App\Services\SaleReversalService;
use App\Services\SaleService;
use App\Services\SavingsLedger;
use App\Services\SavingsLoanPostingService;
use App\Services\StocktakeService;
use App\Services\StoreCreditService;
use App\Services\WalletPinService;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Data sintetis untuk instans dev/sandbox API bridging (docs/RENCANA-BRIDGING.md §6.2): data demo ditambah
 * 40 anggota, sehingga ada 50 anggota dengan keempat status keanggotaan, NRP 18 digit maupun pendek, sebagian
 * tanpa ID Pelanggan USIPA, tanpa pangkat, atau tanpa satker. Anggota sandbox juga diberi simpanan: pokok pendaftaran,
 * saldo awal wajib (dan sukarela untuk sebagian) bertanggal sebulan lalu, setoran sukarela hari ini, dan satu koreksi.
 * Pinjaman dan potong gaji: lihat seedLoansAndDeductions(); toko: lihat seedStore(). Ditolak di production; tidak dijalankan dua kali.
 *
 *     php artisan db:seed --class=BridgingSandboxSeeder
 */
class BridgingSandboxSeeder extends Seeder
{
    public const SANDBOX_SATKER = 'Satker Uji Sandbox';

    private const FIRST_NAMES = ['Ahmad', 'Bambang', 'Dian', 'Endang', 'Ferry', 'Hendra', 'Ika', 'Kartika', 'Lukman', 'Maya'];

    private const LAST_NAMES = ['Saputra', 'Wijaya', 'Rahmawati', 'Hidayat'];

    public function run(MemberService $members, SavingsLedger $ledger, LoanService $loans, SavingsLoanPostingService $postings): void
    {
        if (app()->isProduction() || config('koperasi.bridging.environment') === 'production') {
            throw new RuntimeException('BridgingSandboxSeeder tidak boleh dijalankan di production.');
        }

        // Stok dan saldo awal demo bertanggal sebelum transaksi toko pertama.
        $previousNow = Carbon::getTestNow();
        Carbon::setTestNow(Carbon::createFromFormat('!Y-m-d H:i', LoanCalculator::addMonths(LoanCalculator::currentPeriod(), -2).'-01 03:00', 'UTC'));
        try {
            $this->call(DemoSeeder::class);
        } finally {
            Carbon::setTestNow($previousNow);
        }

        if (Member::query()->where('member_number', self::memberNumber(0))->exists()) {
            $this->command?->warn('Data sandbox bridging sudah ada; dilewati.');

            return;
        }

        DB::transaction(function () use ($members, $ledger, $loans, $postings) {
            $satkers = [
                Satker::query()->where('name', UsipaReferenceSeeder::SATKERS[0])->value('id'),
                Satker::query()->firstOrCreate(['name' => self::SANDBOX_SATKER], ['is_active' => true])->id,
            ];
            $workUnit = WorkUnit::query()->firstOrCreate(['name' => 'Staf Umum'], ['is_active' => true])->id;
            $ranks = Rank::query()->orderBy('sort_order')->pluck('id')->all();
            $membership = MembershipStatus::cases();

            $created = [];
            for ($i = 0; $i < 40; $i++) {
                // Tiap kelompok 10 anggota: 7 aktif, lalu mutasi, pensiun, meninggal.
                $status = $i % 10 < 7 ? MembershipStatus::Active : $membership[$i % 10 - 6];

                $created[$i] = $members->create([
                    'member_number' => self::memberNumber($i),
                    'usipa_customer_id' => $i % 4 === 3 ? null : sprintf('SBX%05d', $i + 1),
                    'name' => self::FIRST_NAMES[$i % 10].' '.self::LAST_NAMES[intdiv($i, 10)],
                    'rank_id' => $i % 9 === 8 ? null : $ranks[$i % count($ranks)],
                    'work_unit_id' => $workUnit,
                    'satker_id' => $i % 7 === 6 ? null : $satkers[$i % 2],
                    'phone' => $i % 3 === 0 ? sprintf('0812000%05d', $i + 1) : null,
                    'status' => $status === MembershipStatus::Active ? MemberStatus::Active : MemberStatus::Inactive,
                    'membership_status' => $status,
                    'joined_at' => now()->subMonths(6 + $i * 3)->toDateString(),
                    'salary_deduction_amount' => 100000,
                ], withPassword: false, recordPrincipal: true)['member'];
            }

            $this->seedSavings($ledger, $created);
            $this->seedLoansAndDeductions($loans, $postings, $created);
            $this->seedStore();
        });

        $this->command?->info('Data sandbox bridging dibuat: 40 anggota tambahan (total 50 dengan data demo) beserta simpanannya.');
    }

    /**
     * Pinjaman dan potong gaji lewat alur yang sama dengan admin: enam pinjaman cair pertengahan bulan lalu, daftar
     * potongan bulan lalu diposting dengan realisasi sintetis (satu anggota hanya terpotong simpanan wajib, sehingga
     * angsurannya menunggak), satu pinjaman dilunasi tunai, dan daftar potongan bulan berjalan dibiarkan `open`.
     * Dilewati bila sudah ada daftar potongan (urutan periode tidak boleh dilompati).
     *
     * @param  array<int, Member>  $members
     */
    private function seedLoansAndDeductions(LoanService $loans, SavingsLoanPostingService $postings, array $members): void
    {
        if (SavingsLoanPosting::query()->exists()) {
            $this->command?->warn('Sudah ada daftar potongan; pinjaman dan potongan sandbox dilewati.');

            return;
        }

        $admin = self::sandboxAdmin();

        $current = LoanCalculator::currentPeriod();
        $previous = LoanCalculator::addMonths($current, -1);
        $previousStart = config('koperasi.savings_loan.posting_start_period');
        $previousNow = Carbon::getTestNow();
        $calculator = app(LoanCalculator::class);
        $borrowers = array_map(fn (int $i) => $members[$i], [0, 1, 2, 4, 5, 6]);

        config(['koperasi.savings_loan.posting_start_period' => $previous]);
        Carbon::setTestNow(Carbon::createFromFormat('!Y-m-d H:i', "{$previous}-15 03:00", 'UTC'));
        try {
            $disbursed = [];
            foreach ($borrowers as $member) {
                [$loan] = $loans->apply($member, $calculator->minAmount(), $calculator->tenors()[0], 'Pinjaman sandbox', "sandbox-loan-{$member->member_number}");
                $disbursed[] = $loans->approve($loan, DisbursementMethod::Transfer, 'SANDBOX', $admin);
            }

            $posting = $postings->create($previous, $admin);
            $lines = ['periode,no_anggota,terpotong'];
            foreach ($posting->items()->with('member')->get() as $item) {
                $short = $item->member_id === $borrowers[1]->id;
                $lines[] = implode(',', [$previous, $item->member->member_number, $short ? $item->wajib_amount : $item->total_amount]);
            }
            $path = (string) tempnam(sys_get_temp_dir(), 'realisasi');
            file_put_contents($path, implode("\n", $lines)."\n");
            $posting = $postings->reconcile($posting, new UploadedFile($path, 'realisasi-sandbox.csv', 'text/csv', null, true), $admin);
            $postings->post($posting, (int) $posting->realization_total, $admin, "sandbox-posting-{$previous}");
            @unlink($path);
        } finally {
            Carbon::setTestNow($previousNow);
            config(['koperasi.savings_loan.posting_start_period' => $previousStart]);
        }

        $paidOff = $disbursed[5]->refresh();
        for ($n = 1; $paidOff->status === LoanStatus::Active && $n <= $paidOff->tenor; $n++) {
            $loans->payInstallment($paidOff, $admin, "sandbox-lunas-{$paidOff->number}-{$n}");
            $paidOff->refresh();
        }

        $postings->create($current, $admin);
    }

    /**
     * Transaksi toko dua bulan lalu, bulan lalu, dan hari ini lewat alur kasir: penjualan tunai dan penjualan dengan
     * saldo anggota demo di setiap bulan, satu retur (dua bulan lalu), satu void, satu pembelian, dan satu opname dengan
     * selisih (bulan lalu). Hari ini juga tiga kredit belanja: berjalan dengan satu angsuran terbayar, lunas, dan batal
     * karena void. Dilewati bila sudah ada transaksi.
     */
    private function seedStore(): void
    {
        if (Sale::query()->exists()) {
            $this->command?->warn('Sudah ada transaksi toko; data toko sandbox dilewati.');

            return;
        }

        $sales = app(SaleService::class);
        $reversals = app(SaleReversalService::class);
        $shifts = app(CashShiftService::class);
        $bills = app(PosBillService::class);
        $admin = self::sandboxAdmin();
        $cashier = User::query()->where('username', 'kasir.demo')->firstOrFail();
        $buyer = Member::query()->where('member_number', '21010001')->firstOrFail();
        app(WalletPinService::class)->change($buyer->wallet, '135790', null);
        $buyer->update(['credit_limit' => 1000000]);
        $credits = app(StoreCreditService::class);
        $tenors = $credits->tenors();
        $products = Product::query()->whereIn('sku', ['DM-003', 'DM-005', 'DM-008'])->orderBy('sku')->get();
        [$sugar, $noodle, $water] = [$products[0], $products[1], $products[2]];

        $sell = function (Product $product, int $quantity, PaymentMethod $method, string $key, ?int $tenor = null) use ($sales, $bills, $cashier, $buyer): Sale {
            $amount = $product->selling_price * $quantity;
            $bill = $method === PaymentMethod::Cash ? null : $bills->authorize(
                $bills->create($cashier, $amount, type: $method === PaymentMethod::Credit ? PosBillType::Credit : PosBillType::Wallet),
                $buyer->refresh(), '135790', $tenor,
            );
            [$sale] = $sales->create($cashier, [['product_id' => $product->id, 'quantity' => $quantity]], null, null, [[
                'method' => $method,
                'amount' => $amount,
                'cash_received' => $method === PaymentMethod::Cash ? $amount : null,
                'pay_token_id' => null,
                'pos_bill_id' => $bill?->id,
                'qris_payment_id' => null,
            ]], null, $key, hash('sha256', $key));

            return $sale;
        };

        $current = LoanCalculator::currentPeriod();
        $previousNow = Carbon::getTestNow();
        try {
            foreach ([-2, -1, 0] as $offset) {
                $period = LoanCalculator::addMonths($current, $offset);
                Carbon::setTestNow($offset === 0 ? $previousNow : Carbon::createFromFormat('!Y-m-d H:i', "{$period}-10 03:00", 'UTC'));
                $shift = $shifts->open($cashier, 100000);
                $sell($sugar, 2, PaymentMethod::Cash, "sandbox-{$period}-tunai");
                $sell($noodle, 5, PaymentMethod::Wallet, "sandbox-{$period}-saldo");

                if ($offset === -2) {
                    $returned = $sell($water, 3, PaymentMethod::Cash, "sandbox-{$period}-retur");
                    $adminShift = $shifts->open($admin, 100000);
                    $reversals->reverse($returned, SaleReversalType::Return, $admin, 'Barang rusak (sandbox)', null, "sandbox-{$period}-retur");
                    $shifts->close($adminShift, $shifts->summarize($adminShift)['expected_cash'], null, $admin);
                }
                if ($offset === -1) {
                    $voided = $sell($water, 1, PaymentMethod::Cash, "sandbox-{$period}-void");
                    $reversals->reverse($voided, SaleReversalType::Void, $admin, 'Salah input (sandbox)', null, "sandbox-{$period}-void");

                    app(PurchaseService::class)->create([
                        'supplier_id' => Supplier::query()->firstOrCreate(['name' => 'CV Pemasok Sandbox'])->id,
                        'invoice_number' => 'SBX-001',
                        'purchased_on' => "{$period}-10",
                    ], [['product_id' => $sugar->id, 'quantity' => 20, 'unit_cost' => $sugar->purchase_price]], $admin);

                    $stocktakes = app(StocktakeService::class);
                    $stocktake = $stocktakes->create('Opname sandbox', $admin);
                    $stocktakes->count($stocktake, [
                        ['product_id' => $noodle->id, 'counted_quantity' => $noodle->refresh()->stock_on_hand - 1],
                        ['product_id' => $water->id, 'counted_quantity' => $water->refresh()->stock_on_hand],
                    ], $admin);
                    $stocktakes->confirm($stocktake, $admin);
                }

                if ($offset === 0 && $tenors !== []) {
                    $credit = fn (Sale $sale): StoreCredit => StoreCredit::query()->where('sale_id', $sale->id)->firstOrFail();
                    $running = $sell($sugar, 6, PaymentMethod::Credit, "sandbox-{$period}-kredit-berjalan", max($tenors));
                    $credits->payInstallment($credit($running), $admin, 'sandbox-kredit-berjalan-1');
                    $paidOff = $sell($noodle, 20, PaymentMethod::Credit, "sandbox-{$period}-kredit-lunas", min($tenors));
                    for ($n = 1; $n <= min($tenors); $n++) {
                        $credits->payInstallment($credit($paidOff), $admin, "sandbox-kredit-lunas-{$n}");
                    }
                    $cancelled = $sell($water, 10, PaymentMethod::Credit, "sandbox-{$period}-kredit-batal", min($tenors));
                    $reversals->reverse($cancelled, SaleReversalType::Void, $admin, 'Salah input (sandbox)', null, "sandbox-{$period}-kredit-batal");
                }

                $shifts->close($shift, $shifts->summarize($shift)['expected_cash'], null, $cashier);
            }
        } finally {
            Carbon::setTestNow($previousNow);
        }
    }

    private static function sandboxAdmin(): User
    {
        $admin = User::query()->firstOrCreate(
            ['username' => 'pengurus.sandbox'],
            ['name' => 'Pengurus Sandbox', 'password' => null, 'is_active' => false, 'must_change_password' => true],
        );
        $admin->assignRole(Role::Admin->value);

        return $admin;
    }

    /**
     * @param  array<int, Member>  $members
     */
    private function seedSavings(SavingsLedger $ledger, array $members): void
    {
        // Saldo awal bertanggal sebulan lalu agar `as_of` lampau menghasilkan angka berbeda dari saldo saat ini.
        $previous = Carbon::getTestNow();
        Carbon::setTestNow(now()->subMonth());
        try {
            foreach ($members as $i => $member) {
                $account = $member->savingsAccount;
                $ledger->record($account, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 50000 * ($i % 12 + 1), null, 'Simpanan wajib dari sistem lama (sandbox)');
                if ($i % 3 === 0) {
                    $ledger->record($account, SavingKind::Sukarela, SavingsTransactionType::OpeningBalance, 25000 * ($i + 1), null, 'Simpanan sukarela dari sistem lama (sandbox)');
                }
            }
        } finally {
            Carbon::setTestNow($previous);
        }

        foreach ($members as $i => $member) {
            if ($i % 5 === 0) {
                $deposit = $ledger->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 100000, null, 'Setoran sukarela (sandbox)');
                if ($i === 0) {
                    $ledger->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Reversal, -100000, null, 'Koreksi: setoran tercatat ganda (sandbox)', reversed: $deposit);
                }
            }
        }
    }

    /** NRP sintetis: separuh 18 digit (format NIP), separuh 8 digit. */
    public static function memberNumber(int $i): string
    {
        return $i % 2 === 0
            ? sprintf('1990%02d%02d2020%02d1%03d', $i % 12 + 1, $i % 28 + 1, $i % 12 + 1, $i)
            : (string) (22010000 + $i);
    }
}
