<?php

namespace App\Models;

use App\Enums\MemberAccountStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $username
 * @property string $name
 * @property string|null $email
 * @property string|null $password Null untuk akun hasil impor yang belum diberi password.
 * @property bool $is_active
 * @property bool $must_change_password
 * @property Carbon|null $temporary_password_expires_at Null = tanpa batas (akun staf) atau password sudah diganti.
 * @property Carbon|null $last_login_at
 * @property-read Member|null $member
 */
#[Fillable(['username', 'name', 'email', 'password', 'is_active', 'must_change_password', 'temporary_password_expires_at'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function accountStatus(): MemberAccountStatus
    {
        return match (true) {
            $this->password === null => MemberAccountStatus::NoPassword,
            $this->must_change_password => MemberAccountStatus::Temporary,
            default => MemberAccountStatus::Activated,
        };
    }

    public function temporaryPasswordExpired(): bool
    {
        return $this->must_change_password && $this->temporary_password_expires_at?->isPast() === true;
    }

    /**
     * @return HasOne<Member, $this>
     */
    public function member(): HasOne
    {
        return $this->hasOne(Member::class);
    }
}
