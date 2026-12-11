<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Penomoran berurutan yang aman terhadap konkurensi (baris dikunci sampai transaksi selesai).
 * Harus dipanggil di dalam DB::transaction. Baris urutan dibuat lewat migration.
 */
class NumberSequence
{
    public function next(string $name): int
    {
        $next = $this->current($name) + 1;
        DB::table('sequences')->where('name', $name)->update(['value' => $next]);

        return $next;
    }

    /**
     * Menyiapkan urutan harian (mis. `PB-20261210`) dan mengembalikan namanya.
     * Panggil SEBELUM DB::transaction: membuat baris urutan di dalam transaksi yang
     * berebut kunci memicu deadlock MySQL. Hari mengikuti config('koperasi.timezone').
     */
    public function daily(string $prefix): string
    {
        $name = $prefix.'-'.now((string) config('koperasi.timezone'))->format('Ymd');
        DB::table('sequences')->insertOrIgnore(['name' => $name, 'value' => 0]);

        return $name;
    }

    /**
     * Nomor dokumen berikutnya dari urutan harian, mis. `PB-20261210-0001`.
     */
    public function nextDaily(string $name): string
    {
        return sprintf('%s-%04d', $name, $this->next($name));
    }

    /**
     * Menyiapkan urutan bulanan (mis. `PJM-2612`, tahun dua digit) dan mengembalikan namanya.
     * Sama seperti daily(): panggil SEBELUM DB::transaction.
     */
    public function monthly(string $prefix): string
    {
        $name = $prefix.'-'.now((string) config('koperasi.timezone'))->format('ym');
        DB::table('sequences')->insertOrIgnore(['name' => $name, 'value' => 0]);

        return $name;
    }

    /**
     * Menaikkan nilai urutan minimal ke $value (dipakai saat nomor diberikan dari luar, mis. impor).
     */
    public function advanceTo(string $name, int $value): void
    {
        if ($value > $this->current($name)) {
            DB::table('sequences')->where('name', $name)->update(['value' => $value]);
        }
    }

    private function current(string $name): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('NumberSequence harus dipakai di dalam transaksi database.');
        }

        $value = DB::table('sequences')->where('name', $name)->lockForUpdate()->value('value');

        if ($value === null) {
            throw new LogicException("Urutan {$name} belum dibuat; tambahkan lewat migration.");
        }

        return (int) $value;
    }
}
