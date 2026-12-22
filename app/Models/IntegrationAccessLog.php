<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu panggilan ke API bridging, termasuk yang ditolak (klien kosong bila token tidak sah).
 *
 * @property int $id
 * @property int|null $integration_client_id
 * @property int|null $token_id
 * @property string $method
 * @property string $path
 * @property array<string, mixed>|null $query
 * @property int $status
 * @property int|null $rows
 * @property int $duration_ms
 * @property string $ip
 * @property string|null $request_id
 * @property Carbon $created_at
 * @property-read IntegrationClient|null $client
 */
#[Fillable(['integration_client_id', 'token_id', 'method', 'path', 'query', 'status', 'rows', 'duration_ms', 'ip', 'request_id', 'created_at'])]
class IntegrationAccessLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['query' => 'array', 'created_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<IntegrationClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(IntegrationClient::class, 'integration_client_id');
    }
}
