<?php

namespace App\Support;

use App\Models\IntegrationClient;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Konteks API bridging (`/api/bridging/v1`): versi kontrak dan klien yang sedang memanggil.
 */
final class BridgingApi
{
    /** Versi kontrak bridging; samakan dengan entri teratas docs/CHANGELOG-BRIDGING.md (dicek test). */
    public const VERSION = '0.8.1';

    public const PREFIX = 'api/bridging/v1';

    /** Token ditandai `expires_soon` sejak sekian hari sebelum kedaluwarsa. */
    public const TOKEN_WARNING_DAYS = 30;

    private const CLIENT = 'bridging.client';

    private const TOKEN = 'bridging.token';

    private const ROWS = 'bridging.rows';

    public static function authenticate(Request $request, IntegrationClient $client, PersonalAccessToken $token): void
    {
        $request->attributes->set(self::CLIENT, $client);
        $request->attributes->set(self::TOKEN, $token);
    }

    public static function client(Request $request): ?IntegrationClient
    {
        $client = $request->attributes->get(self::CLIENT);

        return $client instanceof IntegrationClient ? $client : null;
    }

    public static function token(Request $request): ?PersonalAccessToken
    {
        $token = $request->attributes->get(self::TOKEN);

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /**
     * Jumlah baris data yang dikirim, untuk log akses. Berikan request asli, bukan FormRequest: atribut salinan
     * FormRequest tidak terbaca middleware log.
     */
    public static function recordRows(Request $request, int $rows): void
    {
        $request->attributes->set(self::ROWS, $rows);
    }

    public static function rows(Request $request): ?int
    {
        $rows = $request->attributes->get(self::ROWS);

        return is_int($rows) ? $rows : null;
    }

    /** @return list<string> cakupan token tanpa awalan `bridging:` */
    public static function scopes(PersonalAccessToken $token): array
    {
        return array_values(array_map(
            fn (string $ability) => substr($ability, strlen('bridging:')),
            array_filter((array) $token->abilities, fn ($a) => is_string($a) && str_starts_with($a, 'bridging:')),
        ));
    }
}
