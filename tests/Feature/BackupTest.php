<?php

use App\Services\BackupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->dir = storage_path('framework/testing/backups-'.bin2hex(random_bytes(4)));
    config(['koperasi.backup.path' => $this->dir, 'koperasi.backup.keep_days' => 14]);
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function fakeBackup(string $dir, string $stamp, int $mtime): string
{
    File::ensureDirectoryExists($dir);
    $file = "{$dir}/koperasi-{$stamp}.sql.gz";
    file_put_contents($file, gzencode('-- kosong'));
    touch($file, $mtime);

    return $file;
}

function mysqlClientAvailable(): bool
{
    return Process::run([(string) config('koperasi.backup.mysqldump'), '--version'])->successful()
        && Process::run([(string) config('koperasi.backup.mysql'), '--version'])->successful();
}

it('menghapus backup melewati batas simpan tetapi selalu menyisakan yang terbaru', function () {
    $this->travelTo('2026-12-20 03:00:00');
    $old = fakeBackup($this->dir, '20261201-180000', now()->subDays(19)->getTimestamp());
    $recent = fakeBackup($this->dir, '20261215-180000', now()->subDays(5)->getTimestamp());
    File::put("{$this->dir}/catatan.txt", 'bukan backup');

    expect(app(BackupService::class)->prune())->toBe([$old])
        ->and(File::exists($recent))->toBeTrue()
        ->and(File::exists("{$this->dir}/catatan.txt"))->toBeTrue();

    File::delete($recent);
    $onlyOld = fakeBackup($this->dir, '20261101-180000', now()->subDays(49)->getTimestamp());
    expect(app(BackupService::class)->prune())->toBe([])->and(File::exists($onlyOld))->toBeTrue();
});

it('melaporkan umur backup di health check', function () {
    $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('backup', 'missing');

    fakeBackup($this->dir, '20261209-180000', now()->subHours(30)->getTimestamp());
    $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('backup', 'stale');

    fakeBackup($this->dir, '20261210-180000', now()->subHours(2)->getTimestamp());
    $this->getJson('/api/v1/health')->assertOk()->assertJsonPath('backup', 'ok');
});

it('gagal dengan kode keluar bukan nol bila mysqldump gagal', function () {
    config(['koperasi.backup.mysqldump' => 'mysqldump-tidak-ada-'.bin2hex(random_bytes(3))]);

    $this->artisan('backup:database')->assertFailed();
    expect(glob($this->dir.'/*') ?: [])->toBe([]);
});

it('menolak verifikasi ke database aplikasi sendiri', function () {
    fakeBackup($this->dir, '20261210-180000', now()->getTimestamp());
    config(['koperasi.backup.verify_database' => config('database.connections.mysql.database')]);

    $this->artisan('backup:verify')->assertFailed();
});

it('membuat backup lalu memulihkannya ke database sementara', function () {
    if (! mysqlClientAvailable()) {
        $this->markTestSkipped('Klien mysqldump/mysql tidak tersedia.');
    }

    $this->artisan('backup:database')->assertSuccessful();
    $files = glob($this->dir.'/koperasi-*.sql.gz') ?: [];
    expect($files)->toHaveCount(1)->and(gzdecode((string) file_get_contents($files[0])))->toContain('CREATE TABLE `wallet_transactions`');

    $this->artisan('backup:verify')->assertSuccessful()->expectsOutputToContain('Restore berhasil');

    $remaining = DB::select('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [config('koperasi.backup.verify_database')]);
    expect($remaining)->toBe([]);
});
