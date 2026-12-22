<?php

namespace App\Models;

use App\Enums\SavingsLoanPostingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Potong gaji simpan pinjam satu periode. Simpanan dan pinjaman baru berubah saat diposting.
 *
 * @property int $id
 * @property string $period
 * @property SavingsLoanPostingStatus $status
 * @property int $member_count
 * @property int $installment_count
 * @property int $wajib_total
 * @property int $installment_total
 * @property int $credit_installment_count
 * @property int $credit_total
 * @property string|null $original_filename
 * @property string|null $file_hash
 * @property int|null $realization_total
 * @property int|null $posted_wajib
 * @property int|null $posted_installments
 * @property int|null $posted_credits
 * @property int|null $unallocated_total
 * @property int|null $failed_member_count
 * @property int|null $issue_count
 * @property int|null $control_total
 * @property string|null $idempotency_key
 * @property int $created_by
 * @property int|null $reconciled_by
 * @property Carbon|null $reconciled_at
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 * @property-read User $creator
 * @property-read User|null $reconciler
 * @property-read User|null $poster
 */
class SavingsLoanPosting extends Model
{
    protected $guarded = ['id', 'posted_period', 'open_period'];

    protected $hidden = ['idempotency_key', 'posted_period', 'open_period'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SavingsLoanPostingStatus::class,
            'member_count' => 'integer',
            'installment_count' => 'integer',
            'wajib_total' => 'integer',
            'installment_total' => 'integer',
            'credit_installment_count' => 'integer',
            'credit_total' => 'integer',
            'realization_total' => 'integer',
            'posted_wajib' => 'integer',
            'posted_installments' => 'integer',
            'posted_credits' => 'integer',
            'unallocated_total' => 'integer',
            'failed_member_count' => 'integer',
            'issue_count' => 'integer',
            'control_total' => 'integer',
            'reconciled_at' => 'datetime',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function deductionTotal(): int
    {
        return $this->wajib_total + $this->installment_total + $this->credit_total;
    }

    /**
     * @return HasMany<SavingsLoanPostingItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SavingsLoanPostingItem::class);
    }

    /**
     * @return HasMany<SavingsLoanPostingIssue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(SavingsLoanPostingIssue::class)->orderBy('row_number');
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
    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
