<?php

namespace App\Models;

use App\Enums\MemberStatus;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $member_number
 * @property int $user_id
 * @property string $name
 * @property int $work_unit_id
 * @property string|null $phone
 * @property MemberStatus $status
 * @property Carbon $joined_at
 * @property int $salary_deduction_amount
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 * @property-read WorkUnit $workUnit
 * @property-read Wallet $wallet
 * @property-read SavingsAccount $savingsAccount
 */
#[Fillable(['member_number', 'user_id', 'name', 'work_unit_id', 'phone', 'status', 'joined_at', 'salary_deduction_amount'])]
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
            'joined_at' => 'date',
            'salary_deduction_amount' => 'integer',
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
}
