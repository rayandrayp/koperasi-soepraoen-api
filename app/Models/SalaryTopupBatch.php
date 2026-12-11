<?php

namespace App\Models;

use App\Enums\SalaryTopupStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Batch top-up potong gaji per periode. Saldo baru bertambah saat batch dikonfirmasi.
 *
 * @property int $id
 * @property string $period
 * @property string|null $label
 * @property SalaryTopupStatus $status
 * @property string $original_filename
 * @property string $file_hash
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $invalid_rows
 * @property int $total_credit
 * @property int $total_invalid_amount
 * @property int|null $funds_received
 * @property int $created_by
 * @property int|null $confirmed_by
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $cancelled_at
 * @property string|null $idempotency_key
 * @property Carbon $created_at
 * @property-read User $creator
 * @property-read User|null $confirmer
 */
class SalaryTopupBatch extends Model
{
    protected $guarded = ['id', 'main_confirmed_period'];

    protected $hidden = ['idempotency_key', 'main_confirmed_period'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SalaryTopupStatus::class,
            'total_credit' => 'integer',
            'total_invalid_amount' => 'integer',
            'funds_received' => 'integer',
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isSupplementary(): bool
    {
        return $this->label !== null;
    }

    /**
     * @return HasMany<SalaryTopupItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SalaryTopupItem::class)->orderBy('row_number');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
