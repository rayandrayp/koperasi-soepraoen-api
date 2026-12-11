<?php

namespace App\Models;

use App\Enums\DisbursementMethod;
use App\Enums\LoanStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Pinjaman anggota. `principal_paid` dan `interest_paid` hanya cache dari loan_payments.
 *
 * @property int $id
 * @property string $number
 * @property int $member_id
 * @property int $amount
 * @property int $tenor
 * @property int $interest_rate_bp
 * @property int $admin_fee
 * @property string $purpose
 * @property LoanStatus $status
 * @property int $principal_paid
 * @property int $interest_paid
 * @property Carbon $submitted_at
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property string|null $reject_reason
 * @property DisbursementMethod|null $disbursement_method
 * @property string|null $disbursement_reference
 * @property Carbon|null $disbursed_at
 * @property Carbon|null $paid_off_at
 * @property int|null $import_batch_id
 * @property string|null $legacy_number
 * @property string|null $idempotency_key
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Member $member
 * @property-read User|null $decider
 * @property-read Collection<int, LoanInstallment> $installments
 * @property-read Collection<int, LoanPayment> $payments
 */
class Loan extends Model
{
    protected $guarded = ['id', 'open_member_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'tenor' => 'integer',
            'interest_rate_bp' => 'integer',
            'admin_fee' => 'integer',
            'status' => LoanStatus::class,
            'principal_paid' => 'integer',
            'interest_paid' => 'integer',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
            'disbursement_method' => DisbursementMethod::class,
            'disbursed_at' => 'datetime',
            'paid_off_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /**
     * @return HasMany<LoanInstallment, $this>
     */
    public function installments(): HasMany
    {
        return $this->hasMany(LoanInstallment::class)->orderBy('number');
    }

    /**
     * @return HasMany<LoanPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(LoanPayment::class)->orderBy('id');
    }
}
