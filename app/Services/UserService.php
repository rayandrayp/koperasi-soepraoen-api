<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\CashShift;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Akun staf (admin dan kasir). Akun anggota dikelola lewat MemberService.
 *
 * Selalu harus ada minimal satu admin aktif: penurunan peran dan penonaktifan admin mengunci
 * semua baris admin aktif (urut id) lebih dulu, sehingga dua permintaan bersamaan tidak bisa
 * menghabiskan admin terakhir.
 */
class UserService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array{user: User, password: string}
     */
    public function create(string $username, string $name, Role $role): array
    {
        return DB::transaction(function () use ($username, $name, $role) {
            $password = self::temporaryPassword();

            $user = User::create([
                'username' => $username,
                'name' => $name,
                'password' => $password,
                'is_active' => true,
                'must_change_password' => true,
            ]);
            $user->assignRole($role->value);

            $this->audit->record('user.created', $user, null, ['username' => $username, 'name' => $name, 'role' => $role->value]);

            return ['user' => $user, 'password' => $password];
        });
    }

    public function update(User $user, string $name, Role $role, User $actor): User
    {
        $current = self::roleOf($user);

        if ($role !== $current && $user->is($actor)) {
            throw self::selfNotAllowed('role', 'Anda tidak dapat mengubah peran akun sendiri.');
        }

        return DB::transaction(function () use ($user, $name, $role, $current) {
            if ($role !== $current && $current === Role::Admin && $user->is_active) {
                $this->ensureAnotherActiveAdmin($user);
            }

            $user->update(['name' => $name]);

            if ($role !== $current) {
                $user->syncRoles([$role->value]);
                $this->audit->record('user.role_changed', $user, ['role' => $current->value], ['role' => $role->value]);
            }

            return $user;
        }, attempts: 3);
    }

    public function setActive(User $user, bool $active, User $actor): User
    {
        if (! $active && $user->is($actor)) {
            throw self::selfNotAllowed('user', 'Anda tidak dapat menonaktifkan akun sendiri.');
        }

        return DB::transaction(function () use ($user, $active) {
            // Kunci kumpulan admin lebih dulu (urutan sama dengan update()), baru baris akunnya.
            if (! $active && $user->hasRole(Role::Admin->value)) {
                $this->ensureAnotherActiveAdmin($user);
            }

            /** @var User $locked */
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($locked->is_active === $active) {
                return $locked;
            }

            if (! $active && CashShift::query()->where('user_id', $locked->id)->open()->exists()) {
                throw new BusinessException(ErrorCode::UserHasOpenShift, 'Akun ini masih punya shift terbuka. Tutup shift tersebut lebih dulu.', 409);
            }

            $locked->update(['is_active' => $active]);

            if (! $active) {
                $this->revokeSessions($locked);
            }

            $this->audit->record('user.status_changed', $locked, ['is_active' => ! $active], ['is_active' => $active]);

            return $locked;
        }, attempts: 3);
    }

    public function resetPassword(User $user, User $actor): string
    {
        if ($user->is($actor)) {
            throw self::selfNotAllowed('user', 'Gunakan ganti password untuk akun sendiri.');
        }

        return DB::transaction(function () use ($user) {
            $password = self::temporaryPassword();
            $user->update(['password' => $password, 'must_change_password' => true]);
            $this->revokeSessions($user);
            $this->audit->record('user.password_reset', $user);

            return $password;
        });
    }

    public static function roleOf(User $user): Role
    {
        return $user->hasRole(Role::Admin->value) ? Role::Admin : Role::Kasir;
    }

    /**
     * Mengunci semua admin aktif (urut id) lalu memastikan masih ada admin aktif selain $user.
     */
    private function ensureAnotherActiveAdmin(User $user): void
    {
        $adminIds = User::query()
            ->role(Role::Admin->value)
            ->where('is_active', true)
            ->orderBy('users.id')
            ->lockForUpdate()
            ->pluck('users.id');

        if ($adminIds->reject(fn (mixed $id) => (int) $id === $user->id)->isEmpty()) {
            throw new BusinessException(ErrorCode::LastAdminRequired, 'Harus ada minimal satu admin aktif lain.', 409);
        }
    }

    private static function selfNotAllowed(string $field, string $message): BusinessException
    {
        return new BusinessException(ErrorCode::ValidationFailed, $message, 422, [$field => [$message]]);
    }

    private static function temporaryPassword(): string
    {
        return Str::password(10, symbols: false);
    }

    private function revokeSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }
}
