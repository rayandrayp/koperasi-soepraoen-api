<?php

namespace App\Services;

use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberService
{
    public const SEQUENCE = 'member_number';

    public const PREFIX = 'SPR-';

    public function __construct(
        private readonly NumberSequence $sequence,
        private readonly AuditLogger $audit,
        private readonly SavingsService $savings,
    ) {}

    /**
     * Membuat anggota beserta akun login (username = nomor anggota).
     * Password sementara dikembalikan sekali dan tidak disimpan dalam bentuk asli.
     * $recordPrincipal: catat simpanan pokok pendaftaran (anggota baru; anggota lama lewat impor simpanan awal).
     *
     * @param  array{name: string, work_unit_id: int, phone?: string|null, joined_at: string, salary_deduction_amount?: int, status?: MemberStatus, member_number?: string|null}  $data
     * @return array{member: Member, password: string|null}
     */
    public function create(array $data, bool $withPassword = true, bool $recordPrincipal = false): array
    {
        return DB::transaction(function () use ($data, $withPassword, $recordPrincipal) {
            $number = $data['member_number'] ?? null;

            if ($number === null) {
                $number = self::formatNumber($this->sequence->next(self::SEQUENCE));
            } else {
                $this->sequence->advanceTo(self::SEQUENCE, self::numberValue($number));
            }

            $status = $data['status'] ?? MemberStatus::Active;
            $password = $withPassword ? self::temporaryPassword() : null;

            $user = User::create([
                'username' => $number,
                'name' => $data['name'],
                'password' => $password,
                'is_active' => $status === MemberStatus::Active,
                'must_change_password' => true,
            ]);
            $user->assignRole(Role::Anggota->value);

            $member = Member::create([
                'member_number' => $number,
                'user_id' => $user->id,
                'name' => $data['name'],
                'work_unit_id' => $data['work_unit_id'],
                'phone' => $data['phone'] ?? null,
                'status' => $status,
                'joined_at' => $data['joined_at'],
                'salary_deduction_amount' => $data['salary_deduction_amount'] ?? 0,
            ]);

            if ($recordPrincipal) {
                $this->savings->recordRegistrationPrincipal($member);
            }

            return ['member' => $member, 'password' => $password];
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Member $member, array $data): Member
    {
        return DB::transaction(function () use ($member, $data) {
            $member->update($data);

            if ($member->wasChanged('name')) {
                $member->user->update(['name' => $member->name]);
            }

            return $member;
        });
    }

    public function setStatus(Member $member, MemberStatus $status): Member
    {
        if ($member->status === $status) {
            return $member;
        }

        return DB::transaction(function () use ($member, $status) {
            $old = $member->status;
            $member->update(['status' => $status]);
            $member->user->update(['is_active' => $status === MemberStatus::Active]);

            if ($status === MemberStatus::Inactive) {
                $this->revokeSessions($member->user);
            }

            $this->audit->record('member.status_changed', $member, ['status' => $old->value], ['status' => $status->value]);

            return $member;
        });
    }

    public function resetPassword(Member $member): string
    {
        return DB::transaction(function () use ($member) {
            $password = self::temporaryPassword();
            $member->user->update(['password' => $password, 'must_change_password' => true]);
            $this->revokeSessions($member->user);
            $this->audit->record('member.password_reset', $member);

            return $password;
        });
    }

    public static function formatNumber(int $value): string
    {
        return self::PREFIX.str_pad((string) $value, 4, '0', STR_PAD_LEFT);
    }

    public static function numberValue(string $memberNumber): int
    {
        return (int) substr($memberNumber, strlen(self::PREFIX));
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
