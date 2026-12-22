<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reservasi kedaluwarsa sudah tidak menahan stok tanpa cron ini; jadwal hanya merapikan status dan QRIS di gateway.
Schedule::command('orders:expire')->everyMinute()->withoutOverlapping();

// Backup harian 01.00 WIB; restore diuji mingguan ke database sementara.
Schedule::command('backup:database')->dailyAt('01:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command('backup:verify')->weeklyOn(0, '02:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// Log akses API bridging disimpan BRIDGING_LOG_KEEP_DAYS hari.
Schedule::command('bridging:prune-logs')->dailyAt('03:00')->timezone('Asia/Jakarta')->withoutOverlapping();
