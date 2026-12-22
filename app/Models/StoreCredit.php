<?php

namespace App\Models;

use App\Enums\StoreCreditStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Kredit belanja: bagian penjualan kasir yang dibayar anggota dengan potong gaji, dicicil per bulan
 * (pokok + jasa flat dari pokok). Satu kredit per penjualan.
 *
 * @property int $id
 * @property string $number
 * @property int $member_id
 * @property int $sale_id
 * @property int $amount
 * @property int $tenor
 * @property int $service_rate_bp
 * @property int $total_service
 * @property StoreCreditStatus $status
 * @property int|null $sale_reversal_id
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 * @property-read Sale $sale
 * @property-read Collection<int, StoreCreditInstallment> $installments
 */
class StoreCredit extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'tenor' => 'integer',
            'service_rate_bp' => 'integer',
            'total_service' => 'integer',
            'status' => StoreCreditStatus::class,
            'cancelled_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /**
     * @return HasMany<StoreCreditInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(StoreCreditInstallment::class)->orderBy('number');
    }
}
