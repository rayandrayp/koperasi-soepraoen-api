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
            /** Masih berlaku, tetapi kedaluwarsa dalam 30 hari; buat token pengganti. */
            'expires_soon' => $this->expires_at !== null
                && $this->expires_at->isFuture()
                && $this->expires_at->lte(now()->addDays(BridgingApi::TOKEN_WARNING_DAYS)),
            'created_at' => $this->created_at,
        ];
    }
}
