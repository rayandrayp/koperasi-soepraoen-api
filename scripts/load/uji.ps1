<#
Uji beban lokal (docs/UJI-BEBAN.md). Windows PowerShell 5.1, dari folder repo:
  scripts\load\uji.ps1 siapkan                    buat MySQL uji, isi data, simpan snapshot
  scripts\load\uji.ps1 jalan -Worker 10           pulihkan snapshot, jalankan semua skenario
  scripts\load\uji.ps1 jalan -Worker 10 -Singkat  hanya uji 5 pengguna
  scripts\load\uji.ps1 jalan -Worker 10 -Nama g -Hanya G  satu skenario saja
#>
param(
    [Parameter(Mandatory = $true)][ValidateSet('siapkan', 'jalan')][string]$Perintah,
    [int]$Worker = 10,
    [string]$Nama = "w$Worker",
    [int[]]$Tahap = @(50, 200, 500, 1000, 1200),
    [int]$Ramp = 30,
    [int]$Hold = 60,
    [switch]$Singkat,
    [ValidateSet('', 'A', 'B', 'C', 'D', 'E', 'F', 'G')][string]$Hanya = '',
    [string]$Php = 'C:\wamp64\bin\php\php8.3.14',
    [string]$Mysql = 'C:\wamp64\bin\mysql\mysql9.1.0\bin',
    [string]$Apache = 'C:\wamp64\bin\apache\apache2.4.62.1',
    [string]$K6 = "$env:USERPROFILE\tools\k6\k6.exe"
)
$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path "$PSScriptRoot\..\..").Path
$kerja = "$repo\storage\app\private\uji-beban"
$hasil = "$kerja\hasil\$Nama"
$repoUrl = $repo -replace '\\', '/'
$kerjaUrl = $kerja -replace '\\', '/'
$sql = @('--no-defaults', '-h127.0.0.1', '-P3317', '-uroot')
$proses = [ordered]@{}
# Server memakai 12 thread CPU pertama, k6 memakai 4 terakhir.
$cpuServer = 0x0FFF
$cpuK6 = 0xF000

foreach ($d in 'log', 'cache', 'hasil', 'storage\logs', 'storage\app\public', 'storage\app\private', 'storage\framework\views', 'storage\framework\cache\data', 'storage\framework\sessions') {
    New-Item -ItemType Directory -Force "$kerja\$d" | Out-Null
}
$env:APP_ENV = 'load'
$env:APP_CONFIG_CACHE = 'storage/app/private/uji-beban/cache/config.php'
$env:APP_ROUTES_CACHE = 'storage/app/private/uji-beban/cache/routes.php'
$env:APP_EVENTS_CACHE = 'storage/app/private/uji-beban/cache/events.php'
$env:LARAVEL_STORAGE_PATH = "$repoUrl/storage/app/private/uji-beban/storage"

function Write-Utf8([string]$Path, [string]$Text) { [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding $false)) }

function Invoke-Php([string[]]$Arguments) {
    & "$Php\php.exe" -c "$kerja\php.ini" @Arguments
    if ($LASTEXITCODE -ne 0) { throw "php $Arguments gagal ($LASTEXITCODE)" }
}

function Start-Server([string]$Label, [string]$File, [string[]]$Arguments) {
    $p = Start-Process -FilePath $File -ArgumentList $Arguments -PassThru -WindowStyle Hidden -WorkingDirectory $repo -RedirectStandardOutput "$kerja\log\$Label.out" -RedirectStandardError "$kerja\log\$Label.err"
    $null = $p.Handle
    $p.ProcessorAffinity = $cpuServer
    $proses[$Label] = $p
}

function Wait-Port([int]$Port) {
    for ($i = 0; $i -lt 90; $i++) {
        $c = New-Object Net.Sockets.TcpClient
        try { $c.Connect('127.0.0.1', $Port); return } catch { Start-Sleep -Milliseconds 500 } finally { $c.Close() }
    }
    throw "Port $Port tidak terbuka."
}

function Stop-Semua {
    if ($proses.Contains('mysqld')) { & "$Mysql\mysqladmin.exe" @sql shutdown; $proses['mysqld'].WaitForExit(60000) | Out-Null }
    foreach ($p in $proses.Values) { if (-not $p.HasExited) { & taskkill.exe /T /F /PID $p.Id | Out-Null } }
}

function Start-Mysql {
    if (-not (Test-Path "$kerja\mysql")) {
        & "$Mysql\mysqld.exe" --no-defaults --initialize-insecure "--datadir=$kerjaUrl/mysql" 2>$null
        if ($LASTEXITCODE -ne 0) { throw 'mysqld --initialize-insecure gagal' }
    }
    Start-Server 'mysqld' "$Mysql\mysqld.exe" @('--no-defaults', "--datadir=$kerjaUrl/mysql", '--port=3317', '--bind-address=127.0.0.1', '--mysqlx=OFF',
        '--innodb-flush-log-at-trx-commit=1', '--sync-binlog=1', '--innodb-print-all-deadlocks=ON', '--log-error-verbosity=3', '--slow-query-log=ON', '--long-query-time=0.2',
        "--slow-query-log-file=$kerjaUrl/log/slow.log", '--console')
    Wait-Port 3317
}

function Invoke-Sql([string]$Query, [string]$Database = 'koperasi_load') { & "$Mysql\mysql.exe" @sql -N -B $Database -e $Query }

$ini = "extension_dir=`"$Php\ext`"`nmemory_limit=512M`nupload_max_filesize=10M`npost_max_size=12M`ndate.timezone=UTC`n"
foreach ($e in 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'exif', 'openssl', 'pdo_mysql', 'zip', 'sodium') { $ini += "extension=$e`n" }
$ini += "zend_extension=`"$Php\ext\php_opcache.dll`"`nopcache.enable=1`nopcache.memory_consumption=128`nopcache.max_accelerated_files=10000`nopcache.cache_id=uji-beban`n"
Write-Utf8 "$kerja\php.ini" $ini

if ($Perintah -eq 'siapkan') {
    try {
        if (-not (Test-Path "$repo\.env.load")) {
            $kunci = 'base64:' + (& "$Php\php.exe" -n -r 'echo base64_encode(random_bytes(32));')
            Write-Utf8 "$repo\.env.load" ([IO.File]::ReadAllText("$PSScriptRoot\env.load.example") -replace '(?m)^APP_KEY=.*$', "APP_KEY=$kunci")
        }
        Remove-Item "$kerja\cache\*.php" -ErrorAction SilentlyContinue
        Start-Mysql
        Invoke-Sql 'SET GLOBAL innodb_flush_log_at_trx_commit=0; SET GLOBAL sync_binlog=0; CREATE DATABASE IF NOT EXISTS koperasi_load CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' 'mysql'
        Invoke-Php @('scripts/load/periksa.php', 'lingkungan')
        Invoke-Php @('artisan', 'migrate:fresh', '--force')
        Invoke-Php @('artisan', 'db:seed', '--class=LoadTestSeeder', '--force')
        Invoke-Php @('artisan', 'stock:check')
        Invoke-Php @('artisan', 'wallet:check')
        & "$Mysql\mysqldump.exe" @sql --single-transaction --set-gtid-purged=OFF "--result-file=$kerja\snapshot.sql" koperasi_load
        if ($LASTEXITCODE -ne 0) { throw 'mysqldump gagal' }
        "Snapshot: $([math]::Round((Get-Item "$kerja\snapshot.sql").Length / 1MB)) MB"
    } finally { Stop-Semua }
    return
}

New-Item -ItemType Directory -Force $hasil | Out-Null
Get-ChildItem $hasil -File | Remove-Item
Remove-Item "$kerja\log\slow.log", "$kerja\log\httpd.log", "$kerja\storage\logs\*.log" -ErrorAction SilentlyContinue
$sesi = "$kerja\sesi.json"
Write-Utf8 $sesi '[]'

function Invoke-K6([string]$Skenario, [string]$Label, [int]$Vus = 5, [int]$NaikDetik = $Ramp, [int]$TahanDetik = $Hold) {
    Write-Utf8 "$kerja\tahap.txt" $Label
    $arg = @('run', '--quiet', '--no-usage-report', '--no-color', '--log-format', 'raw', '--console-output', "$hasil\$Label.log", '-e', "SKENARIO=$Skenario", '-e', "VUS=$Vus", '-e', "RAMP=$NaikDetik", '-e', "HOLD=$TahanDetik",
        '-e', "SESI=$kerjaUrl/sesi.json", '-e', "KELUAR=$($hasil -replace '\\', '/')/$Label.json", "$repoUrl/scripts/load/uji.js")
    $p = Start-Process -FilePath $K6 -ArgumentList $arg -PassThru -WindowStyle Hidden -RedirectStandardOutput "$hasil\$Label.out" -RedirectStandardError "$hasil\$Label.err"
    $null = $p.Handle
    $p.ProcessorAffinity = $cpuK6
    $p.WaitForExit()
    Write-Utf8 "$kerja\tahap.txt" 'jeda'
    if (-not (Test-Path "$hasil\$Label.json")) { throw "k6 $Label gagal: $(Get-Content "$hasil\$Label.err" -Tail 5)" }
    "$(Get-Date -Format HH:mm:ss) $Label selesai (kode $($p.ExitCode))" | Out-Host
    return $p.ExitCode
}

function Test-Dipilih([string]$Skenario) { return -not $Hanya -or $Hanya -eq $Skenario }

function Save-Sesi([string]$Label) {
    $baru = @(Get-Content "$hasil\$Label.log" -ErrorAction SilentlyContinue | Where-Object { $_ -like 'SESI|*' } | ForEach-Object { $_.Substring(5) })
    $lama = [IO.File]::ReadAllText($sesi).Trim().TrimStart('[').TrimEnd(']')
    if ($lama) { $baru = @($lama) + $baru }
    Write-Utf8 $sesi ('[' + ($baru -join ',') + ']')
    # Cookie sesi tidak ikut tersimpan di folder hasil.
    $log = @(Get-Content "$hasil\$Label.log" -ErrorAction SilentlyContinue | Where-Object { $_ -notlike 'SESI|*' })
    Write-Utf8 "$hasil\$Label.log" ($log -join "`n")
}

$pemantau = $null
try {
    Start-Mysql
    Invoke-Php @('scripts/load/periksa.php', 'lingkungan')
    Invoke-Sql 'SET GLOBAL innodb_flush_log_at_trx_commit=0; SET GLOBAL sync_binlog=0; SET GLOBAL slow_query_log=OFF; DROP DATABASE koperasi_load; CREATE DATABASE koperasi_load CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' 'mysql'
    & cmd.exe /c "`"$Mysql\mysql.exe`" $($sql -join ' ') koperasi_load < `"$kerja\snapshot.sql`""
    if ($LASTEXITCODE -ne 0) { throw 'Pemulihan snapshot gagal' }
    Invoke-Sql 'SET GLOBAL innodb_flush_log_at_trx_commit=1; SET GLOBAL sync_binlog=1; SET GLOBAL slow_query_log=ON; ANALYZE TABLE products, orders, order_items, sales, wallets, wallet_transactions, sessions, cache' | Out-Null
    Remove-Item "$kerja\cache\*.php" -ErrorAction SilentlyContinue
    Invoke-Php @('scripts/load/periksa.php', 'cache-config') | Out-Null
    foreach ($c in 'route:cache', 'event:cache') { Invoke-Php @('artisan', $c) | Out-Null }

    $env:PHP_FCGI_CHILDREN = "$Worker"; $env:PHP_FCGI_MAX_REQUESTS = '0'; $env:PHP_FCGI_BACKLOG = '511'
    Start-Server 'php-cgi' "$Php\php-cgi.exe" @('-c', "$kerjaUrl/php.ini", '-b', '127.0.0.1:9140')
    Write-Utf8 "$kerja\apache.conf" ([IO.File]::ReadAllText("$PSScriptRoot\apache.conf").Replace('@REPO@', $repoUrl).Replace('@KERJA@', $kerjaUrl).Replace('@WORKER@', "$Worker").Replace('@APACHE@', ($Apache -replace '\\', '/')))
    Start-Server 'httpd' "$Apache\bin\httpd.exe" @('-f', "$kerjaUrl/apache.conf")
    Wait-Port 8140
    Start-Server 'jadwal' "$Php\php.exe" @('-c', "$kerjaUrl/php.ini", 'artisan', 'schedule:work')
    Start-Sleep 2
    foreach ($p in Get-CimInstance Win32_Process | Where-Object { $_.ParentProcessId -in @($proses['mysqld'].Id, $proses['php-cgi'].Id, $proses['httpd'].Id) }) { (Get-Process -Id $p.ProcessId).ProcessorAffinity = $cpuServer }

    Write-Utf8 "$kerja\tahap.txt" 'jeda'
    $pemantau = Start-Process powershell.exe -PassThru -WindowStyle Hidden -ArgumentList @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSScriptRoot\pantau.ps1`"", '-Kerja', "`"$kerja`"", '-Keluar', "`"$hasil\pantau.csv`"", '-Mysql', "`"$Mysql`"",
        '-MysqlPid', $proses['mysqld'].Id, '-PhpPid', $proses['php-cgi'].Id, '-HttpdPid', $proses['httpd'].Id)

    $null = Invoke-K6 'SESI' 'sesi-awal-singkat' | Out-Null
    Save-Sesi 'sesi-awal-singkat'
    $n = ([regex]::Matches([IO.File]::ReadAllText($sesi), '"u":')).Count
    if ($n -lt 1203) { throw "Hanya $n dari 1203 akun berhasil masuk; lihat $hasil\sesi-awal-singkat.log" }
    $null = Invoke-K6 'A' 'singkat-A' 5 5 20
    $null = Invoke-K6 'C' 'singkat-C' 6 5 20
    Invoke-Php @('scripts/load/periksa.php', 'kueri') | Set-Content "$hasil\kueri-per-endpoint.txt" -Encoding utf8
    if ($Singkat) { return }

    if (Test-Dipilih 'B') {
        $null = Invoke-K6 'B' 'B-login'
        Save-Sesi 'B-login'
    }
    if (Test-Dipilih 'G') { $null = Invoke-K6 'G' 'G-kode-bayar' }
    foreach ($s in 'A', 'C' | Where-Object { Test-Dipilih $_ }) {
        foreach ($v in $Tahap) {
            $kode = @(Invoke-K6 $s "$s-$v" $v)[-1]
            Start-Sleep 5
            if ($kode -eq 99) { "$s berhenti di $v pengguna: error melewati 5%." ; break }
        }
    }
    # Jendela rate limit kasir (60 penjualan per menit) dikosongkan sebelum D dan F.
    if (Test-Dipilih 'D') { Start-Sleep 60; $null = Invoke-K6 'D' 'D-rebutan-stok' }
    if (Test-Dipilih 'E') { $null = Invoke-K6 'E' 'E-rebutan-saldo' }
    if (Test-Dipilih 'F') { Start-Sleep 60; $null = Invoke-K6 'F' 'F-ulangan' }
    $null = Invoke-K6 'REKON' 'rekonsiliasi'
    & "$Php\php.exe" -c "$kerja\php.ini" scripts/load/periksa.php data "$hasil\data.json"
    & "$Php\php.exe" -c "$kerja\php.ini" artisan stock:check
    & "$Php\php.exe" -c "$kerja\php.ini" artisan wallet:check

    Invoke-Sql "SELECT error_number, error_name, sum_error_raised FROM performance_schema.events_errors_summary_global_by_error WHERE sum_error_raised > 0 AND error_number IS NOT NULL" | Set-Content "$hasil\galat-mysql.tsv" -Encoding utf8
    Invoke-Sql "SELECT name, count FROM information_schema.innodb_metrics WHERE name IN ('lock_deadlocks','lock_timeouts','lock_row_lock_waits','lock_row_lock_time_max','lock_row_lock_time_avg'); SHOW GLOBAL STATUS LIKE 'Max_used_connections'; SHOW VARIABLES LIKE 'max_connections'" | Set-Content "$hasil\innodb.tsv" -Encoding utf8
} finally {
    if ($pemantau -and -not $pemantau.HasExited) { & taskkill.exe /T /F /PID $pemantau.Id | Out-Null }
    Stop-Semua
    Copy-Item "$kerja\log\mysqld.err", "$kerja\log\httpd.log", "$kerja\log\slow.log", "$kerja\storage\logs\*.log" $hasil -ErrorAction SilentlyContinue
}
