<?php

namespace App\Http\Requests\IntegrationClient;

use App\Enums\IntegrationClientStatus;
use App\Models\IntegrationClient;
use App\Validation\IntegrationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateIntegrationClientRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var IntegrationClient $client */
        $client = $this->route('integrationClient');

        return [
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('integration_clients', 'name')->ignore($client->id)],
            'environment_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            /** `revoked` menolak semua akses dan menghapus semua token klien. */
            'status' => ['sometimes', Rule::enum(IntegrationClientStatus::class)],
            ...IntegrationRules::allowedIps(required: false),
        ];
    }
}
