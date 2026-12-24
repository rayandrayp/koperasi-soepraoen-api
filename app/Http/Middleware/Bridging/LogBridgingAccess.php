<?php

namespace App\Http\Middleware\Bridging;

use App\Models\IntegrationAccessLog;
use App\Support\BridgingApi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mencatat setiap panggilan API bridging setelah respons dikirim, termasuk yang ditolak (klien kosong bila
 * token tidak sah), kecuali yang ditahan LimitRejectedCalls. Header tidak dicatat karena token ada di `Authorization`.
 */
class LogBridgingAccess
{
    private const STARTED = 'bridging.started';

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::STARTED, hrtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $started = $request->attributes->get(self::STARTED);

        // terminate() tetap dipanggil walau permintaan ditahan LimitRejectedCalls sebelum handle().
        if (! is_int($started)) {
            return;
        }

        $query = $request->query();

        IntegrationAccessLog::create([
            'integration_client_id' => BridgingApi::client($request)?->id,
            'token_id' => BridgingApi::token($request)?->id,
            'method' => $request->method(),
            'path' => mb_substr('/'.$request->path(), 0, 255),
            'query' => $query === [] ? null : $query,
            'status' => $response->getStatusCode(),
            'rows' => BridgingApi::rows($request),
            'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            'ip' => (string) $request->ip(),
            'request_id' => $response->headers->get('X-Request-Id'),
        ]);
    }
}
