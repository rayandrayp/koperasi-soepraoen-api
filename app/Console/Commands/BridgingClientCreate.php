<?php

namespace App\Console\Commands;

use App\Services\IntegrationClientService;
use App\Validation\IntegrationRules;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

#[Signature('bridging:client-create {name : Nama klien, mis. "PUSKOPAD Sandbox"} {--ip=* : IP atau CIDR yang diizinkan (boleh berulang)} {--note= : Catatan (kontak teknis, keperluan)}')]
#[Description('Membuat klien integrasi API bridging. Token dibuat terpisah dengan bridging:token-issue.')]
class BridgingClientCreate extends Command
{
    public function handle(IntegrationClientService $clients): int
    {
        $data = [
            'name' => (string) $this->argument('name'),
            'allowed_ips' => array_values(array_map('strval', (array) $this->option('ip'))),
        ];
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:100', Rule::unique('integration_clients', 'name')],
            ...IntegrationRules::allowedIps(required: true),
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $note = $this->option('note');
        $client = $clients->create($data['name'], $data['allowed_ips'], is_string($note) && $note !== '' ? $note : null, null);

        $this->info("Klien #{$client->id} \"{$client->name}\" dibuat.");
        if ($client->allowed_ips === []) {
            $this->warn('Belum ada IP yang diizinkan: semua panggilan akan ditolak sampai IP ditambahkan.');
        }

        return self::SUCCESS;
    }
}
