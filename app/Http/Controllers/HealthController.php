<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /**
     * Cek kesehatan layanan
     *
     * Memeriksa koneksi database dan umur backup terakhir. Mengembalikan 503 (`SERVICE_UNAVAILABLE`) bila database tidak dapat dihubungi.
     *
     * @unauthenticated
     */
    public function __invoke(BackupService $backups): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            report($e);

            throw new BusinessException(ErrorCode::ServiceUnavailable, 'Database tidak dapat dihubungi.', 503);
        }

        return response()->json([
            'status' => 'ok',
            'database' => 'ok',
            /** Backup terakhir: `ok`, `stale` (lebih tua dari BACKUP_MAX_AGE_HOURS), atau `missing`. Tidak memengaruhi status. */
            'backup' => $backups->status()['status'],
            'time' => now()->toIso8601String(),
        ]);
    }
}
