<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $salary_topup_batch_id
 * @property int $row_number
 * @property array<string, string> $raw
 * @property int|null $member_id
 * @property int|null $amount
 * @property bool $is_valid
 * @property list<string>|null $errors
 * @property list<string>|null $warnings
 * @property string|null $credited_period
 * @property int|null $wallet_transaction_id
 * @property-read Member|null $member
 * @property-read WalletTransaction|null $walletTransaction
 */
class SalaryTopupItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'amount' => 'integer',
            'is_valid' => 'boolean',
            'errors' => 'array',
            'warnings' => 'array',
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
     * Mutasi saldo `topup_salary` hasil konfirmasi; null sebelum dikredit.
     *
     * @return BelongsTo<WalletTransaction, $this>
     */
    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }
}
