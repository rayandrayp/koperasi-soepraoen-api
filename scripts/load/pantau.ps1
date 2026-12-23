# Mencatat CPU, RAM, dan koneksi MySQL tiap 3 detik selama uji beban. Dijalankan oleh uji.ps1.
param([string]$Kerja, [string]$Keluar, [string]$Mysql, [int]$MysqlPid, [int]$PhpPid, [int]$HttpdPid)
$inti = [Environment]::ProcessorCount
function Get-Keluarga([int]$Induk) { @(Get-Process -Id $Induk -ErrorAction SilentlyContinue) + @(Get-CimInstance Win32_Process -Filter "ParentProcessId=$Induk" | ForEach-Object { Get-Process -Id $_.ProcessId -ErrorAction SilentlyContinue }) }
$anggota = @{ mysql = Get-Keluarga $MysqlPid; php = Get-Keluarga $PhpPid; httpd = Get-Keluarga $HttpdPid }
$lalu = @{}
'waktu;tahap;cpu_total;cpu_php;cpu_mysql;cpu_httpd;cpu_k6;ram_bebas_mb;ram_php_mb;ram_mysql_mb;ram_httpd_mb;ram_k6_mb;koneksi;berjalan;menunggu_kunci' | Set-Content $Keluar -Encoding ascii
while ($true) {
    $kini = Get-Date
    $anggota.k6 = @(Get-Process k6 -ErrorAction SilentlyContinue)
    $cpu = @{}; $ram = @{}
    foreach ($k in 'php', 'mysql', 'httpd', 'k6') {
        $total = 0.0; $ram[$k] = 0
        foreach ($p in $anggota[$k]) { try { $p.Refresh(); $total += $p.TotalProcessorTime.TotalSeconds; $ram[$k] += $p.WorkingSet64 / 1MB } catch { } }
        # Persen dari seluruh thread CPU komputer.
        $cpu[$k] = if ($lalu[$k] -and $total -ge $lalu[$k].t) { 100 * ($total - $lalu[$k].t) / ($kini - $lalu[$k].w).TotalSeconds / $inti } else { 0 }
        $lalu[$k] = @{ t = $total; w = $kini }
    }
    $semua = (Get-CimInstance Win32_PerfFormattedData_PerfOS_Processor -Filter "Name='_Total'").PercentProcessorTime
    $bebas = (Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1KB
    $status = @{}
    & "$Mysql\mysql.exe" --no-defaults '-h127.0.0.1' '-P3317' -uroot -N -B -e "SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected','Threads_running','Innodb_row_lock_current_waits')" 2>$null | ForEach-Object { $a = $_ -split "`t"; $status[$a[0]] = $a[1] }
    $angka = @($semua, $cpu.php, $cpu.mysql, $cpu.httpd, $cpu.k6, $bebas, $ram.php, $ram.mysql, $ram.httpd, $ram.k6) | ForEach-Object { [math]::Round($_, 1).ToString([Globalization.CultureInfo]::InvariantCulture) }
    (@($kini.ToString('HH:mm:ss'), (Get-Content "$Kerja\tahap.txt" -ErrorAction SilentlyContinue)) + $angka + @($status.Threads_connected, $status.Threads_running, $status.Innodb_row_lock_current_waits)) -join ';' | Add-Content $Keluar -Encoding ascii
    Start-Sleep -Milliseconds 2000
}
