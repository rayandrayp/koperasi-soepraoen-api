<?php

namespace App\Http\Controllers;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /**
     * Cek kesehatan layanan
     *
     * Memeriksa koneksi database. Mengembalikan 503 (`SERVICE_UNAVAILABLE`) bila database tidak dapat dihubungi.
     *
     * @unauthenticated
     */
    public function __invoke(): JsonResponse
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
            'time' => now()->toIso8601String(),
        ]);
    }
}
