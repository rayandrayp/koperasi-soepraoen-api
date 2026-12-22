<?php

namespace App\Http\Requests\IntegrationClient;

use App\Validation\IntegrationRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreIntegrationClientRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Nama klien, mis. `PUSKOPAD Sandbox`. */
            'name' => ['required', 'string', 'max:100', Rule::unique('integration_clients', 'name')],
            /** Catatan bebas (kontak teknis, keperluan). */
            'environment_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...IntegrationRules::allowedIps(required: true),
        ];
    }
}
