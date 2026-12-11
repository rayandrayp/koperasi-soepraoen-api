<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reservasi kedaluwarsa sudah tidak menahan stok tanpa cron ini; jadwal hanya merapikan status dan QRIS di gateway.
Schedule::command('orders:expire')->everyMinute()->withoutOverlapping();
