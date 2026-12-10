<?php

namespace App\Imports;

use App\Models\ImportBatch;
use App\Models\ImportRow;

interface Importer
{
    /**
     * @return list<string>
     */
    public function requiredColumns(): array;

    /**
     * Memvalidasi semua baris sekaligus (termasuk duplikat di dalam berkas dan data yang sudah ada).
     *
     * @param  list<array<string, string>>  $rows
     * @return list<array{data: array<string, mixed>|null, errors: list<string>}>
     */
    public function validate(array $rows): array;

    /**
     * Menyimpan baris valid. Dipanggil di dalam transaksi; mengisi result_id tiap baris.
     *
     * @param  list<ImportRow>  $rows
     */
    public function commit(array $rows, ImportBatch $batch): void;
}
