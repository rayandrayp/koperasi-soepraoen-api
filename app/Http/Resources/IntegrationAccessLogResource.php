<?php

namespace App\Http\Resources;

use App\Models\IntegrationAccessLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin IntegrationAccessLog
 */
class IntegrationAccessLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'created_at' => $this->created_at,
            /** Klien pemanggil; null bila token tidak sah. */
            'integration_client_id' => $this->integration_client_id,
            'client_name' => $this->client?->name,
            'token_id' => $this->token_id,
            'method' => $this->method,
            'path' => $this->path,
            /** Parameter query string. */
            'query' => $this->query,
            'status' => $this->status,
            /** Jumlah baris data yang dikirim; null untuk respons tanpa daftar data. */
            'rows' => $this->rows,
            'duration_ms' => $this->duration_ms,
            'ip' => $this->ip,
            'request_id' => $this->request_id,
        ];
    }
}
