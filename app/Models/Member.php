<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $member_number NRP/NIP/No Anggota USIPA
 * @property string|null $usipa_customer_id
 * @property int $user_id
 * @property string $name
 * @property int|null $rank_id
 * @property int $work_unit_id
 * @property int|null $satker_id
 * @property string|null $phone
 * @property MemberStatus $status
 * @property MembershipStatus $membership_status
 * @property Carbon $joined_at
 * @property int $salary_deduction_amount
 * @property int|null $credit_limit batas kredit belanja khusus anggota ini; null = ikut pangkat
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read WorkUnit $workUnit
 * @property-read Rank|null $rank
 * @property-read Satker|null $satker
 * @property-read Wallet $wallet
 * @property-read SavingsAccount $savingsAccount
 * @property-read Collection<int, StoreCredit> $storeCredits
 */
#[Fillable(['member_number', 'usipa_customer_id', 'user_id', 'name', 'rank_id', 'work_unit_id', 'satker_id', 'phone', 'status', 'membership_status', 'joined_at', 'salary_deduction_amount', 'credit_limit'])]
class Member extends Model
{
    /** @use HasFactory<MemberFactory> */
    use HasFactory;

    /**
     * Setiap anggota punya tepat satu dompet dan satu rekening simpanan sejak dibuat.
     */
    protected static function booted(): void
    {
        static::created(function (Member $member) {
            Wallet::create(['member_id' => $member->id]);
            SavingsAccount::create(['member_id' => $member->id]);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => MemberStatus::class,
            'membership_status' => MembershipStatus::class,
            'joined_at' => 'date',
            'salary_deduction_amount' => 'integer',
            'credit_limit' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<WorkUnit, $this>
     */
    public function workUnit(): BelongsTo
    {
        return $this->belongsTo(WorkUnit::class);
    }

    /**
     * @return BelongsTo<Rank, $this>
     */
    public function rank(): BelongsTo
    {
        return $this->belongsTo(Rank::class);
    }

    /**
     * @return BelongsTo<Satker, $this>
     */
    public function satker(): BelongsTo
    {
        return $this->belongsTo(Satker::class);
    }

    /**
     * @return HasOne<Wallet, $this>
     */
    public function wallet(): HasOne
    {
        return $this->hasOne(Wallet::class);
    }

    /**
     * @return HasOne<SavingsAccount, $this>
     */
    public function savingsAccount(): HasOne
    {
        return $this->hasOne(SavingsAccount::class);
    }

    /**
     * @return HasMany<StoreCredit, $this>
     */
    public function storeCredits(): HasMany
    {
        return $this->hasMany(StoreCredit::class);
    }
}
