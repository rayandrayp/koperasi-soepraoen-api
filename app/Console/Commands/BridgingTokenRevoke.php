<?php

namespace App\Console\Commands;

use App\Services\IntegrationClientService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('bridging:token-revoke {client : ID atau nama klien} {token : ID token}')]
#[Description('Mencabut satu token klien integrasi.')]
class BridgingTokenRevoke extends Command
{
    public function handle(IntegrationClientService $clients): int
    {
        $client = BridgingTokenIssue::findClient((string) $this->argument('client'));
        $token = $client?->tokens()->whereKey((int) $this->argument('token'))->first();

        if ($client === null || $token === null) {
            $this->error('Klien atau token tidak ditemukan.');

            return self::FAILURE;
        }

        $clients->revokeToken($client, $token);
        $this->info("Token #{$token->id} \"{$token->name}\" dicabut.");

        return self::SUCCESS;
    }
}
