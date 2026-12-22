<?php

namespace App\Http\Controllers\Bridging;

use App\Http\Controllers\Controller;
use App\Support\BridgingApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PingController extends Controller
{
    /**
     * Uji koneksi dan token
     *
     * Tidak butuh cakupan. Periksa `environment` untuk memastikan yang dipanggil adalah lingkungan yang benar
     * (`sandbox` = dev berisi data sintetis, `production` = data koperasi). Simpan `server_time` bila perlu
     * menyamakan jam dengan server.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $client = BridgingApi::client($request);
        $token = BridgingApi::token($request);

        return new JsonResponse([
            'data' => [
                /** Nama klien integrasi pemilik token. */
                'client' => (string) $client?->name,
                /** `sandbox` atau `production`. */
                'environment' => (string) config('koperasi.bridging.environment'),
                /**
                 * Cakupan token: `members`, `savings`, `loans`, `deductions`, `store`.
                 *
                 * @var list<string>
                 */
                'scopes' => $token === null ? [] : BridgingApi::scopes($token),
                /** Masa berlaku token (ISO 8601 UTC); null = tanpa batas. */
                'token_expires_at' => $token?->expires_at?->toIso8601ZuluString(),
                /** Waktu server (ISO 8601 UTC). */
                'server_time' => now()->toIso8601ZuluString(),
                /** Versi kontrak API bridging. */
                'api_version' => BridgingApi::VERSION,
            ],
        ]);
    }
}
