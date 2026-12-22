<?php

namespace App\Http\Resources;

use App\Support\BridgingApi;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Token klien integrasi tanpa teks tokennya (teks hanya dikirim sekali saat dibuat).
 *
 * @mixin PersonalAccessToken
 */
class IntegrationTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            /**
             * Cakupan: `members`, `savings`, `loans`, `deductions`, `store`.
             *
             * @var list<string>
             */
            'scopes' => BridgingApi::scopes($this->resource),
            'last_used_at' => $this->last_used_at,
            'expires_at' => $this->expires_at,
            'created_at' => $this->created_at,
        ];
    }
}
