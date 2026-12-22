<?php

namespace App\Services;

use App\Enums\BridgingScope;
use App\Enums\ErrorCode;
use App\Enums\IntegrationClientStatus;
use App\Exceptions\BusinessException;
use App\Models\IntegrationClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Klien integrasi dan tokennya (dipakai endpoint admin dan command server). Setiap perubahan dicatat di audit log.
 */
class IntegrationClientService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $allowedIps
     */
    public function create(string $name, array $allowedIps, ?string $note, ?int $createdBy): IntegrationClient
    {
        $client = IntegrationClient::create([
            'name' => $name,
            'environment_note' => $note,
            'status' => IntegrationClientStatus::Active,
            'allowed_ips' => $allowedIps,
            'created_by' => $createdBy,
        ]);

        $this->audit->record('integration_client.created', $client, null, [
            'name' => $name,
            'allowed_ips' => $client->allowed_ips,
        ]);

        return $client;
    }

    /**
     * Mencabut klien (`status` = revoked) sekaligus menghapus semua tokennya, sehingga mengaktifkan kembali
     * klien tidak menghidupkan token lama.
     *
     * @param  array{name?: string, environment_note?: string|null, allowed_ips?: list<string>, status?: IntegrationClientStatus}  $changes
     */
    public function update(IntegrationClient $client, array $changes): IntegrationClient
    {
        return DB::transaction(function () use ($client, $changes) {
            $old = $client->only(['name', 'environment_note', 'allowed_ips']) + ['status' => $client->status->value];
            $client->fill($changes)->save();

            $deletedTokens = 0;
            if ($client->status === IntegrationClientStatus::Revoked) {
                $deletedTokens = $client->tokens()->delete();
            }

            $new = $client->only(['name', 'environment_note', 'allowed_ips']) + ['status' => $client->status->value];
            $changed = array_keys(array_filter($new, fn (mixed $value, string $key) => $value !== $old[$key], ARRAY_FILTER_USE_BOTH));
            $this->audit->record(
                'integration_client.updated',
                $client,
                array_intersect_key($old, array_flip($changed)),
                array_intersect_key($new, array_flip($changed)) + ($deletedTokens > 0 ? ['tokens_deleted' => $deletedTokens] : []),
            );

            return $client;
        });
    }

    /**
     * Token baru; teks token hanya ada di hasil ini dan tidak dapat dilihat lagi.
     *
     * @param  list<BridgingScope>  $scopes
     */
    public function issueToken(IntegrationClient $client, string $name, array $scopes, ?int $expiresInDays): NewAccessToken
    {
        if (! $client->isActive()) {
            throw new BusinessException(ErrorCode::ValidationFailed, 'Klien integrasi sudah dicabut; aktifkan dulu sebelum membuat token.', 422);
        }

        $days = $expiresInDays ?? (int) config('koperasi.bridging.token_ttl_days');
        $expiresAt = Carbon::now()->addDays($days);
        $abilities = array_values(array_unique(array_map(fn (BridgingScope $s) => $s->ability(), $scopes)));

        $token = $client->createToken($name, $abilities, $expiresAt);

        $this->audit->record('integration_token.issued', $client, null, [
            'token_id' => $token->accessToken->id,
            'name' => $name,
            'abilities' => $abilities,
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ]);

        return $token;
    }

    public function revokeToken(IntegrationClient $client, PersonalAccessToken $token): void
    {
        $token->delete();

        $this->audit->record('integration_token.revoked', $client, [
            'token_id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
        ]);
    }
}
