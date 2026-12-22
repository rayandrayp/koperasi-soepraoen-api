<?php

namespace App\Console\Commands;

use App\Enums\BridgingScope;
use App\Exceptions\BusinessException;
use App\Models\IntegrationClient;
use App\Services\IntegrationClientService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bridging:token-issue {client : ID atau nama klien} {--name=token : Nama token} {--scope=* : Cakupan: members, savings, loans, deductions, store (boleh berulang)} {--days= : Masa berlaku (hari); bawaan BRIDGING_TOKEN_TTL_DAYS}')]
#[Description('Membuat token klien integrasi. Teks token hanya ditampilkan sekali di terminal.')]
class BridgingTokenIssue extends Command
{
    public function handle(IntegrationClientService $clients): int
    {
        $client = self::findClient((string) $this->argument('client'));
        if ($client === null) {
            $this->error('Klien tidak ditemukan.');

            return self::FAILURE;
        }

        $scopes = [];
        foreach ((array) $this->option('scope') as $value) {
            $scope = BridgingScope::tryFrom((string) $value);
            if ($scope === null) {
                $this->error("Cakupan tidak dikenal: {$value}. Pilihan: ".implode(', ', array_column(BridgingScope::cases(), 'value')).'.');

                return self::FAILURE;
            }
            $scopes[] = $scope;
        }

        $days = $this->option('days');
        if ($days !== null && (filter_var($days, FILTER_VALIDATE_INT) === false || (int) $days < 1 || (int) $days > 730)) {
            $this->error('--days harus 1–730.');

            return self::FAILURE;
        }

        try {
            $token = $clients->issueToken($client, (string) $this->option('name'), $scopes, $days === null ? null : (int) $days);
        } catch (BusinessException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Token #{$token->accessToken->id} untuk \"{$client->name}\", berlaku sampai {$token->accessToken->expires_at?->toIso8601ZuluString()}.");
        $this->line('Simpan sekarang; token tidak dapat dilihat lagi:');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }

    public static function findClient(string $idOrName): ?IntegrationClient
    {
        return ctype_digit($idOrName)
            ? IntegrationClient::query()->find((int) $idOrName)
            : IntegrationClient::query()->where('name', $idOrName)->first();
    }
}
