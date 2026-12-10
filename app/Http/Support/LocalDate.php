<?php

namespace App\Http\Support;

use Illuminate\Support\Carbon;

/**
 * Tanggal dari klien berarti hari di zona toko (config('koperasi.timezone')); database menyimpan UTC.
 */
final class LocalDate
{
    public static function today(): string
    {
        return now((string) config('koperasi.timezone'))->toDateString();
    }

    public static function startOfDayUtc(string $date): Carbon
    {
        return Carbon::parse($date, (string) config('koperasi.timezone'))->startOfDay()->utc();
    }

    public static function endOfDayUtc(string $date): Carbon
    {
        return Carbon::parse($date, (string) config('koperasi.timezone'))->endOfDay()->utc();
    }
}
