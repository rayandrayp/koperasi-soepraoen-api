<?php

namespace App\Http\Requests\IntegrationClient;

use App\Enums\BridgingScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssueIntegrationTokenRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Nama token, mis. `server-sinkron-2027`. */
            'name' => ['required', 'string', 'max:100'],
            /** Cakupan data yang boleh dibaca. Boleh kosong (mis. token pemantau yang hanya memanggil `/ping`). */
            'scopes' => ['present', 'array'],
            'scopes.*' => ['string', 'distinct', Rule::enum(BridgingScope::class)],
            /** Masa berlaku (hari); bawaan `BRIDGING_TOKEN_TTL_DAYS` (365). */
            'expires_in_days' => ['sometimes', 'integer', 'min:1', 'max:730'],
        ];
    }
}
