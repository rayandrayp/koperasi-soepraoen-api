<?php

namespace App\Http\Resources;

use App\Models\IntegrationClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin IntegrationClient
 */
class IntegrationClientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'environment_note' => $this->environment_note,
            'status' => $this->status,
            /** IP atau CIDR yang diizinkan; kosong = semua ditolak. */
            'allowed_ips' => $this->allowed_ips,
            'last_used_at' => $this->last_used_at,
            'created_at' => $this->created_at,
            /** Token aktif (dimuat di detail dan setelah perubahan). */
            'tokens' => IntegrationTokenResource::collection($this->whenLoaded('tokens')),
        ];
    }
}
