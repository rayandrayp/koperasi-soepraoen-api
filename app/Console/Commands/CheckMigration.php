<?php

namespace App\Console\Commands;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Enums\StockMovementType;
use App\Enums\StoreCreditStatus;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Member;
use App\Models\Product;
use App\Services\SavingsLoanPeriods;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pemeriksaan sesudah perpindahan data (docs/PERPINDAHAN-DATA.md). Gagal hanya bila angka yang tercatat berbeda dari
 * total kontrol atau dari ledger; hal lain yang perlu dilihat manusia ditampilkan sebagai catatan.
 */
#[Signature('migration:check')]
#[Description('Membandingkan hasil impor data lama dengan total kontrol dan ledger (hanya membaca).')]
class CheckMigration extends Command
{
    private const LIST_LIMIT = 20;

    public function handle(): int
    {
        $ok = $this->checkImports();
        $this->showStock();
        $this->showNotes();
        $this->showSchedules('pinjaman', 'loans', 'loan_installments', 'loan_id', LoanStatus::Active->value);
        $this->showSchedules('kredit belanja', 'store_credits', 'store_credit_installments', 'store_credit_id', StoreCreditStatus::Active->value);

        $this->newLine();
        foreach (['stock:check', 'wallet:check', 'savings-loan:check'] as $command) {
            $ok = $this->call($command) === self::SUCCESS && $ok;
        }

        $this->newLine();
        $ok ? $this->info('Hasil impor cocok dengan total kontrol dan ledger.') : $this->error('Ada angka yang tidak cocok. Jangan lanjutkan sebelum sebabnya diketahui.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function checkImports(): bool
    {
        $ok = true;
        $rows = [];

        foreach (ImportType::cases() as $type) {
            $batches = ImportBatch::query()->where('type', $type)->get();
            $committed = $batches->filter(fn (ImportBatch $batch) => $batch->status === ImportStatus::Committed);
            $control = (int) $committed->sum('control_total');
            $recorded = $this->recordedAmount($type);
            $matches = $recorded === null || $recorded === $control;
            $ok = $ok && $matches;

            $rows[] = [
                $type->value,
                $committed->count(),
                (int) $committed->sum('valid_rows'),
                (int) $committed->sum('invalid_rows'),
                $batches->filter(fn (ImportBatch $batch) => $batch->status === ImportStatus::Draft)->count(),
                $recorded === null ? '-' : self::rupiah($control),
                $recorded === null ? '-' : self::rupiah($recorded),
                match (true) {
                    $committed->isEmpty() => 'belum diimpor',
                    $recorded === null => 'diproses',
                    $matches => 'cocok',
                    default => 'TIDAK COCOK',
                },
            ];
        }

        $this->table(['Impor', 'Diproses', 'Baris masuk', 'Baris dilewati', 'Draft', 'Total kontrol', 'Tercatat', 'Hasil'], $rows);

        return $ok;
    }

    /**
     * Nominal yang benar-benar tercatat dari impor, dihitung dari ledger. Pinjaman dan kredit: nominal dikurangi pokok
     * yang sudah terbayar di sistem lama, sehingga tetap cocok setelah ada angsuran baru.
     */
    private function recordedAmount(ImportType $type): ?int
    {
        return match ($type) {
            ImportType::Products, ImportType::Members => null,
            ImportType::OpeningBalances => (int) DB::table('wallet_transactions')->where('type', 'opening_balance')->where('reference_type', 'import_batch')->sum('amount'),
            ImportType::OpeningSavings => (int) DB::table('savings_transactions')->where('type', 'opening_balance')->where('reference_type', 'import_batch')->sum('amount'),
            ImportType::OpeningLoans => (int) DB::table('loans')->whereNotNull('import_batch_id')->sum('amount')
                - (int) DB::table('loan_payments')->where('type', 'migration')->sum('principal'),
            ImportType::OpeningStoreCredits => (int) DB::table('store_credits')->whereNotNull('import_batch_id')->sum('amount')
                - (int) DB::table('store_credit_payments')->where('type', 'migration')->sum('principal'),
        };
    }

    private function showStock(): void
    {
        $stock = DB::table('stock_movements')
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.type', StockMovementType::OpeningStock->value)
            ->selectRaw('COALESCE(SUM(quantity), 0) AS quantity, COALESCE(SUM(quantity * purchase_price), 0) AS cost, COALESCE(SUM(quantity * selling_price), 0) AS price')
            ->first();

        $this->line(sprintf(
            'Stok awal: %s barang, nilai beli %s, nilai jual %s (harga saat ini). Cocokkan dengan nilai persediaan sistem lama.',
            number_format((int) $stock?->quantity, 0, ',', '.'),
            self::rupiah((int) $stock?->cost),
            self::rupiah((int) $stock?->price),
        ));
    }

    private function showNotes(): void
    {
        $active = fn () => Member::query()->where('status', MemberStatus::Active);
        $notes = [
            'anggota terdaftar' => Member::query()->count(),
            'anggota nonaktif' => Member::query()->where('status', MemberStatus::Inactive)->count(),
            'anggota aktif belum punya password (belum bisa masuk)' => $active()->whereHas('user', fn ($query) => $query->whereNull('password'))->count(),
            'anggota aktif tanpa simpanan sama sekali' => $active()->whereHas('savingsAccount', fn ($query) => $query->whereRaw('balance_pokok + balance_wajib + balance_sukarela = 0'))->count(),
            'anggota aktif tanpa pangkat (kredit memakai batas bawaan)' => $active()->whereNull('rank_id')->count(),
            'anggota aktif tanpa satker' => $active()->whereNull('satker_id')->count(),
            'anggota aktif tanpa ID Pelanggan USIPA' => $active()->whereNull('usipa_customer_id')->count(),
            'produk aktif berstok 0' => Product::query()->where('is_active', true)->where('stock_on_hand', 0)->count(),
        ];

        $this->newLine();
        $this->line('Untuk dicocokkan:');
        foreach ($notes as $label => $count) {
            $this->line("- {$count} {$label}");
        }

        $cutoffs = $this->cutoffDates();
        if ($cutoffs->count() > 1) {
            $this->warn('Tanggal cut-off saldo dan simpanan tidak seragam: '.$cutoffs->implode(', ').'.');
        }
        if (config('koperasi.savings_loan.posting_start_period') === null) {
            $this->warn('SAVINGS_LOAN_POSTING_START belum diisi: potong gaji pertama memakai bulan berjalan.');
        }
    }

    /**
     * @return Collection<int, string>
     */
    private function cutoffDates(): Collection
    {
        return ImportRow::query()
            ->whereIn('import_batch_id', ImportBatch::query()
                ->where('status', ImportStatus::Committed)
                ->whereIn('type', [ImportType::OpeningBalances, ImportType::OpeningSavings])
                ->select('id'))
            ->selectRaw("DISTINCT JSON_UNQUOTE(JSON_EXTRACT(data, '$.tanggal_cutoff')) AS cutoff")
            ->pluck('cutoff')
            ->sort()
            ->values();
    }

    /**
     * Pinjaman/kredit impor yang angsuran berikutnya bukan bulan potong gaji pertama: menunggak, sudah dibayar di muka,
     * atau periode/jumlah angsuran di berkas keliru.
     */
    private function showSchedules(string $label, string $table, string $installments, string $foreignKey, string $activeStatus): void
    {
        $start = SavingsLoanPeriods::next();
        $next = DB::table($installments)->whereNull('paid_at')->select($foreignKey)->selectRaw('MIN(period) AS period')->groupBy($foreignKey);

        $rows = DB::table($table)
            ->joinSub($next, 'n', "n.{$foreignKey}", '=', "{$table}.id")
            ->join('members', 'members.id', '=', "{$table}.member_id")
            ->whereNotNull("{$table}.import_batch_id")
            ->where("{$table}.status", $activeStatus)
            ->where('n.period', '<>', $start)
            ->orderBy('n.period')
            ->get(["{$table}.number", "{$table}.legacy_number", 'members.member_number', 'n.period']);

        if ($rows->isEmpty()) {
            return;
        }

        $this->warn("{$rows->count()} {$label} yang angsuran berikutnya bukan {$start}. Pastikan memang menunggak atau dibayar di muka:");
        $this->table(['Nomor', 'Nomor lama', 'NRP', 'Angsuran berikutnya', 'Arti'], $rows->take(self::LIST_LIMIT)->map(fn (object $row) => [
            $row->number,
            $row->legacy_number ?? '-',
            $row->member_number,
            $row->period,
            $row->period < $start ? 'menunggak' : 'dibayar di muka / belum mulai',
        ])->all());
        if ($rows->count() > self::LIST_LIMIT) {
            $this->line('… dan '.($rows->count() - self::LIST_LIMIT).' lainnya.');
        }
    }

    private static function rupiah(int $amount): string
    {
        return 'Rp '.number_format($amount, 0, ',', '.');
    }
}
