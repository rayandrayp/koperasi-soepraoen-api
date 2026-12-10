<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Exceptions\BusinessException;
use App\Imports\CsvReader;
use App\Imports\Importer;
use App\Imports\MemberImporter;
use App\Imports\ProductImporter;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Alur impor: unggah → batch draft tervalidasi (pratinjau) → commit sekali, atau batal.
 */
class ImportService
{
    public function __construct(
        private readonly CsvReader $csv,
        private readonly Container $container,
        private readonly AuditLogger $audit,
    ) {}

    public function create(ImportType $type, UploadedFile $file, User $user): ImportBatch
    {
        $importer = $this->importer($type);
        $parsed = $this->csv->read((string) $file->getRealPath());

        $missing = array_diff($importer->requiredColumns(), $parsed['headers']);
        if ($missing !== []) {
            throw ValidationException::withMessages([
                'file' => ['Kolom wajib tidak ada: '.implode(', ', $missing).'.'],
            ]);
        }

        $results = $importer->validate(array_column($parsed['rows'], 'values'));
        $validCount = count(array_filter($results, fn (array $result) => $result['errors'] === []));

        return DB::transaction(function () use ($type, $file, $user, $parsed, $results, $validCount) {
            $batch = ImportBatch::create([
                'type' => $type,
                'status' => ImportStatus::Draft,
                'original_filename' => $file->getClientOriginalName(),
                'file_hash' => hash_file('sha256', (string) $file->getRealPath()),
                'total_rows' => count($results),
                'valid_rows' => $validCount,
                'invalid_rows' => count($results) - $validCount,
                'created_by' => $user->id,
            ]);

            $records = [];
            foreach ($parsed['rows'] as $index => $row) {
                $records[] = [
                    'import_batch_id' => $batch->id,
                    'row_number' => $row['line'],
                    'raw' => json_encode($row['values'], JSON_THROW_ON_ERROR),
                    'data' => $results[$index]['data'] === null ? null : json_encode($results[$index]['data'], JSON_THROW_ON_ERROR),
                    'errors' => $results[$index]['errors'] === [] ? null : json_encode($results[$index]['errors'], JSON_THROW_ON_ERROR),
                    'is_valid' => $results[$index]['errors'] === [],
                ];
            }

            foreach (array_chunk($records, 500) as $chunk) {
                ImportRow::query()->insert($chunk);
            }

            return $batch;
        });
    }

    public function commit(ImportBatch $batch, User $user): ImportBatch
    {
        return DB::transaction(function () use ($batch, $user) {
            /** @var ImportBatch $locked */
            $locked = ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);

            /** @var list<ImportRow> $rows */
            $rows = $locked->rows()->get()->all();
            $importer = $this->importer($locked->type);

            // Data bisa berubah sejak pratinjau (mis. SKU dibuat manual); baris yang tadinya valid harus tetap valid.
            $recheck = $importer->validate(array_map(fn (ImportRow $row) => $row->raw, $rows));
            foreach ($rows as $index => $row) {
                if ($row->is_valid && $recheck[$index]['errors'] !== []) {
                    throw new BusinessException(
                        ErrorCode::ImportStale,
                        "Baris {$row->row_number} tidak lagi valid sejak pratinjau dibuat. Unggah ulang berkas.",
                        409,
                    );
                }
            }

            $validRows = array_values(array_filter($rows, fn (ImportRow $row) => $row->is_valid));
            if ($validRows === []) {
                throw new BusinessException(ErrorCode::ImportEmpty, 'Tidak ada baris valid untuk diproses.');
            }

            $importer->commit($validRows, $locked);

            $locked->update([
                'status' => ImportStatus::Committed,
                'committed_by' => $user->id,
                'committed_at' => now(),
            ]);

            $this->audit->record('import.committed', $locked, null, [
                'type' => $locked->type->value,
                'file_hash' => $locked->file_hash,
                'committed_rows' => count($validRows),
                'skipped_rows' => $locked->invalid_rows,
            ]);

            return $locked;
        });
    }

    public function cancel(ImportBatch $batch): ImportBatch
    {
        return DB::transaction(function () use ($batch) {
            /** @var ImportBatch $locked */
            $locked = ImportBatch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);
            $locked->update(['status' => ImportStatus::Cancelled, 'cancelled_at' => now()]);

            return $locked;
        });
    }

    /**
     * CSV baris bermasalah: kolom asli + nomor baris + daftar kesalahan, untuk diklarifikasi.
     */
    public function invalidRowsCsv(ImportBatch $batch): string
    {
        $rows = $batch->rows()->where('is_valid', false)->get();
        $columns = array_keys($rows->first()->raw ?? []);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return '';
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, ['baris', ...$columns, 'kesalahan'], ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($stream, [
                $row->row_number,
                ...array_map(fn (string $column) => $row->raw[$column] ?? '', $columns),
                implode('; ', $row->errors ?? []),
            ], ',', '"', '');
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function ensureDraft(ImportBatch $batch): void
    {
        match ($batch->status) {
            ImportStatus::Committed => throw new BusinessException(ErrorCode::ImportAlreadyCommitted, 'Impor ini sudah diproses.', 409),
            ImportStatus::Cancelled => throw new BusinessException(ErrorCode::ImportCancelled, 'Impor ini sudah dibatalkan.', 409),
            ImportStatus::Draft => null,
        };
    }

    private function importer(ImportType $type): Importer
    {
        return $this->container->make(match ($type) {
            ImportType::Products => ProductImporter::class,
            ImportType::Members => MemberImporter::class,
        });
    }
}
