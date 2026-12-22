<?php

namespace App\Models;

use App\Enums\IntegrationClientStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sistem luar yang memanggil API bridging (mis. server PUSKOPAD). Token Sanctum dimiliki klien, bukan user,
 * sehingga tidak dapat dipakai di API frontend.
 *
 * @property int $id
 * @property string $name
 * @property string|null $environment_note
 * @property IntegrationClientStatus $status
 * @property list<string> $allowed_ips IP atau CIDR yang diizinkan; kosong = semua ditolak
 * @property Carbon|null $last_used_at
 * @property int|null $created_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User|null $creator
 * @property-read Collection<int, PersonalAccessToken> $tokens
 */
#[Fillable(['name', 'environment_note', 'status', 'allowed_ips', 'created_by'])]
class IntegrationClient extends Model
{
    use HasApiTokens;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => IntegrationClientStatus::class,
            'allowed_ips' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<IntegrationAccessLog, $this>
     */
    public function accessLogs(): HasMany
    {
        return $this->hasMany(IntegrationAccessLog::class);
    }

    public function isActive(): bool
    {
        return $this->status === IntegrationClientStatus::Active;
    }
}
