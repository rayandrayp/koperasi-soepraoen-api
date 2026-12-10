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
