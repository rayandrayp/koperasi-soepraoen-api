<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly SavingsService $savings,
    ) {}

    /**
     * Membuat anggota beserta akun login (username = NRP/nomor anggota).
     * Password sementara dikembalikan sekali dan tidak disimpan dalam bentuk asli.
     * $recordPrincipal: catat simpanan pokok pendaftaran (anggota baru; anggota lama lewat impor simpanan awal).
     *
     * @param  array{member_number: string, name: string, work_unit_id: int, usipa_customer_id?: string|null, rank_id?: int|null, satker_id?: int|null, phone?: string|null, joined_at: string, salary_deduction_amount?: int, credit_limit?: int|null, status?: MemberStatus, membership_status?: MembershipStatus}  $data
     * @return array{member: Member, password: string|null}
     */
    public function create(array $data, bool $withPassword = true, bool $recordPrincipal = false): array
    {
        return DB::transaction(function () use ($data, $withPassword, $recordPrincipal) {
            $number = $data['member_number'];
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
                'usipa_customer_id' => $data['usipa_customer_id'] ?? null,
                'user_id' => $user->id,
                'name' => $data['name'],
                'rank_id' => $data['rank_id'] ?? null,
                'work_unit_id' => $data['work_unit_id'],
                'satker_id' => $data['satker_id'] ?? null,
                'phone' => $data['phone'] ?? null,
                'status' => $status,
                'membership_status' => $data['membership_status'] ?? MembershipStatus::Active,
                'joined_at' => $data['joined_at'],
                'salary_deduction_amount' => $data['salary_deduction_amount'] ?? 0,
                'credit_limit' => $data['credit_limit'] ?? null,
            ]);

            if ($recordPrincipal) {
                $this->savings->recordRegistrationPrincipal($member);
            }

            return ['member' => $member, 'password' => $password];
        }, attempts: 3);
    }

    /**
     * NRP yang berubah ikut mengganti username login dan tercatat di audit log.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Member $member, array $data): Member
    {
        return DB::transaction(function () use ($member, $data) {
            $oldNumber = $member->member_number;
            $oldLimit = $member->credit_limit;
            $member->update($data);

            if ($member->wasChanged('credit_limit')) {
                $this->audit->record('member.credit_limit_changed', $member, ['credit_limit' => $oldLimit], ['credit_limit' => $member->credit_limit]);
            }

            if ($member->wasChanged('name')) {
                $member->user->update(['name' => $member->name]);
            }

            if ($member->wasChanged('member_number')) {
                $member->user->update(['username' => $member->member_number]);
                $this->audit->record('member.number_changed', $member, ['member_number' => $oldNumber], ['member_number' => $member->member_number]);
            }

            return $member;
        });
    }

    public function setStatus(Member $member, MemberStatus $status): Member
    {
        if ($member->status === $status) {
            return $member;
        }

        if ($status === MemberStatus::Active && $member->membership_status === MembershipStatus::Deceased) {
            throw new BusinessException(ErrorCode::MemberDeceased, 'Anggota berstatus Meninggal Dunia; akun tidak dapat diaktifkan.', 422);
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

    /**
     * Status keanggotaan USIPA. Meninggal Dunia sekaligus menonaktifkan akun; status lain tidak mengubah akun.
     */
    public function setMembershipStatus(Member $member, MembershipStatus $status, string $reason): Member
    {
        if ($member->membership_status === $status) {
            return $member;
        }

        return DB::transaction(function () use ($member, $status, $reason) {
            $old = $member->membership_status;
            $member->update(['membership_status' => $status]);

            $this->audit->record(
                'member.membership_status_changed',
                $member,
                ['membership_status' => $old->value],
                ['membership_status' => $status->value, 'reason' => $reason],
            );

            if ($status === MembershipStatus::Deceased) {
                $this->setStatus($member, MemberStatus::Inactive);
            }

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
