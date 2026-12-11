<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Backup database MySQL dengan mysqldump (gzip) dan verifikasi restore ke database sementara.
 * Kata sandi dikirim lewat variabel lingkungan MYSQL_PWD, tidak lewat argumen baris perintah.
 */
class BackupService
{
    private const PREFIX = 'koperasi-';

    private const VERIFY_CONNECTION = 'backup_verify';

    private const ADMIN_CONNECTION = 'backup_admin';

    /**
     * Membuat backup baru dan mengembalikan path berkasnya.
     */
    public function create(): string
    {
        $directory = $this->directory();
        File::ensureDirectoryExists($directory);

        $name = self::PREFIX.now()->utc()->format('Ymd-His');
        $sql = "{$directory}/{$name}.sql";
        $gzip = "{$sql}.gz";
        $connection = $this->connection();

        $result = Process::timeout(3600)
            ->env(['MYSQL_PWD' => (string) $connection['password']])
            ->run([
                (string) config('koperasi.backup.mysqldump'),
                '--host='.$connection['host'],
                '--port='.$connection['port'],
                '--user='.$connection['username'],
                '--single-transaction',
                '--quick',
                '--routines',
                '--triggers',
                '--no-tablespaces',
                '--default-character-set=utf8mb4',
                '--result-file='.$sql,
                (string) $connection['database'],
            ]);

        if (! $result->successful()) {
            File::delete($sql);

            throw new RuntimeException('mysqldump gagal: '.trim($result->errorOutput()));
        }

        $this->compress($sql, $gzip);
        File::delete($sql);

        return $gzip;
    }

    /**
     * Menghapus backup yang lebih tua dari batas simpan; backup terbaru selalu dipertahankan.
     *
     * @return list<string> berkas yang dihapus
     */
    public function prune(): array
    {
        $cutoff = now()->subDays((int) config('koperasi.backup.keep_days'))->getTimestamp();
        $files = $this->files();
        array_pop($files);

        $deleted = [];
        foreach ($files as $file) {
            if (File::lastModified($file) < $cutoff) {
                File::delete($file);
                $deleted[] = $file;
            }
        }

        return $deleted;
    }

    public function latest(): ?string
    {
        $files = $this->files();

        return $files === [] ? null : end($files);
    }

    /**
     * `ok`, `stale` (lebih tua dari batas), atau `missing`.
     *
     * @return array{status: string, last_at: string|null}
     */
    public function status(): array
    {
        $latest = $this->latest();

        if ($latest === null) {
            return ['status' => 'missing', 'last_at' => null];
        }

        $time = Carbon::createFromTimestamp(File::lastModified($latest));
        $stale = $time->lt(now()->subHours((int) config('koperasi.backup.max_age_hours')));

        return ['status' => $stale ? 'stale' : 'ok', 'last_at' => $time->toIso8601String()];
    }

    /**
     * Memulihkan backup ke database sementara lalu memeriksa isinya: tabel inti ada, cache stok dan saldo
     * sama dengan buku mutasinya. Database sementara selalu dihapus setelahnya.
     *
     * @return array{file: string, tables: int, rows: array<string, int>, problems: list<string>}
     */
    public function verify(?string $file = null): array
    {
        $file ??= $this->latest() ?? throw new RuntimeException('Belum ada berkas backup.');
        $database = (string) config('koperasi.backup.verify_database');
        $connection = $this->connection();

        if ($database === $connection['database']) {
            throw new RuntimeException('BACKUP_VERIFY_DATABASE tidak boleh sama dengan database aplikasi.');
        }

        $sql = tempnam(sys_get_temp_dir(), 'restore');
        if ($sql === false) {
            throw new RuntimeException('Tidak dapat membuat berkas sementara.');
        }

        // Koneksi terpisah: DDL memicu implicit commit dan tidak boleh mengganggu transaksi koneksi aplikasi.
        Config::set('database.connections.'.self::ADMIN_CONNECTION, $connection);
        $live = DB::connection(self::ADMIN_CONNECTION);
        $live->statement("DROP DATABASE IF EXISTS `{$database}`");
        $live->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        try {
            $this->decompress($file, $sql);
            $input = fopen($sql, 'r');

            $result = Process::timeout(3600)
                ->env(['MYSQL_PWD' => (string) $connection['password']])
                ->input($input)
                ->run([
                    (string) config('koperasi.backup.mysql'),
                    '--host='.$connection['host'],
                    '--port='.$connection['port'],
                    '--user='.$connection['username'],
                    '--default-character-set=utf8mb4',
                    $database,
                ]);

            if (is_resource($input)) {
                fclose($input);
            }

            if (! $result->successful()) {
                throw new RuntimeException('Restore gagal: '.trim($result->errorOutput()));
            }

            return ['file' => $file, ...$this->inspect($database)];
        } finally {
            DB::purge(self::VERIFY_CONNECTION);
            $live->statement("DROP DATABASE IF EXISTS `{$database}`");
            DB::purge(self::ADMIN_CONNECTION);
            @unlink($sql);
        }
    }

    /**
     * @return array{tables: int, rows: array<string, int>, problems: list<string>}
     */
    private function inspect(string $database): array
    {
        Config::set('database.connections.'.self::VERIFY_CONNECTION, [...$this->connection(), 'database' => $database]);
        $db = DB::connection(self::VERIFY_CONNECTION);

        $tables = count($db->select('SHOW TABLES'));
        $rows = [];
        $problems = [];

        foreach (['migrations', 'users', 'members', 'products', 'stock_movements', 'sales', 'wallets', 'wallet_transactions', 'orders', 'audit_logs'] as $table) {
            try {
                $rows[$table] = (int) $db->table($table)->count();
            } catch (\Throwable) {
                $problems[] = "Tabel {$table} tidak ada di backup.";
            }
        }

        if ($problems === []) {
            $stock = $db->table('products')
                ->leftJoinSub($db->table('stock_movements')->selectRaw('product_id, SUM(quantity) AS total')->groupBy('product_id'), 'm', 'm.product_id', '=', 'products.id')
                ->whereRaw('products.stock_on_hand <> COALESCE(m.total, 0)')
                ->count();
            if ($stock > 0) {
                $problems[] = "{$stock} produk: stok tidak sama dengan jumlah mutasi.";
            }

            $wallets = $db->table('wallets')
                ->leftJoinSub($db->table('wallet_transactions')->selectRaw('wallet_id, SUM(amount) AS total')->groupBy('wallet_id'), 't', 't.wallet_id', '=', 'wallets.id')
                ->whereRaw('wallets.balance <> COALESCE(t.total, 0)')
                ->count();
            if ($wallets > 0) {
                $problems[] = "{$wallets} dompet: saldo tidak sama dengan jumlah mutasi.";
            }

            if (($rows['migrations'] ?? 0) < count(File::files(database_path('migrations')))) {
                $problems[] = 'Backup memuat lebih sedikit migrasi daripada aplikasi saat ini.';
            }
        }

        return ['tables' => $tables, 'rows' => $rows, 'problems' => $problems];
    }

    /**
     * @return list<string> berkas backup, terlama dulu
     */
    private function files(): array
    {
        $files = glob($this->directory().'/'.self::PREFIX.'*.sql.gz') ?: [];
        sort($files);

        return $files;
    }

    private function directory(): string
    {
        return rtrim((string) config('koperasi.backup.path'), '/\\');
    }

    /**
     * @return array{host: string, port: string|int, username: string, password: string|null, database: string}&array<string, mixed>
     */
    private function connection(): array
    {
        /** @var array{host: string, port: string|int, username: string, password: string|null, database: string}&array<string, mixed> $config */
        $config = config('database.connections.'.config('database.default'));

        return $config;
    }

    private function compress(string $source, string $target): void
    {
        $in = fopen($source, 'rb');
        $out = gzopen($target, 'wb6');

        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak dapat mengompres backup.');
        }

        while (! feof($in)) {
            gzwrite($out, (string) fread($in, 1 << 20));
        }

        fclose($in);
        gzclose($out);
    }

    private function decompress(string $source, string $target): void
    {
        $in = gzopen($source, 'rb');
        $out = fopen($target, 'wb');

        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak dapat membaca berkas backup.');
        }

        while (! gzeof($in)) {
            fwrite($out, (string) gzread($in, 1 << 20));
        }

        gzclose($in);
        fclose($out);
    }
}
