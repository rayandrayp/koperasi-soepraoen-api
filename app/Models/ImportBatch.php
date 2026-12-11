<?php

namespace App\Models;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property ImportType $type
 * @property ImportStatus $status
 * @property string $original_filename
 * @property string $file_hash
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $invalid_rows
 * @property int|null $total_amount Impor saldo awal: total saldo baris valid.
 * @property int|null $control_total Impor saldo awal: total kontrol dari sistem lama, diisi saat commit.
 * @property int $created_by
 * @property int|null $committed_by
 * @property Carbon|null $committed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 */
class ImportBatch extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ImportType::class,
            'status' => ImportStatus::class,
            'total_amount' => 'integer',
            'control_total' => 'integer',
            'committed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<ImportRow, $this>
     */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class)->orderBy('row_number');
    }
}
