<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\MemberAccountStatus;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\PasswordSkipReason;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use App\Models\Member;
use App\Models\User;
use App\Support\TemporaryPassword;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class MemberService
{
    /** Satu hash bcrypt sekitar 0,2 detik; batas ini menjaga permintaan jauh di bawah batas waktu PHP. */
    public const ISSUE_LIMIT = 50;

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
            $password = $withPassword ? TemporaryPassword::generate() : null;

            $user = User::create([
                'username' => $number,
                'name' => $data['name'],
                'password' => $password,
                'is_active' => $status === MemberStatus::Active,
                'must_change_password' => true,
                'temporary_password_expires_at' => $withPassword ? self::passwordExpiry() : null,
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
            $password = TemporaryPassword::generate();
            $member->user->update([
                'password' => $password,
                'must_change_password' => true,
                'temporary_password_expires_at' => self::passwordExpiry(),
            ]);
            $this->revokeSessions($member->user);
            $this->audit->record('member.password_reset', $member);

            return $password;
        });
    }

    /**
     * Password sementara untuk banyak anggota yang akunnya belum pernah dipakai. Akun yang sudah aktif tidak tersentuh.
     * Hash dihitung sebelum transaksi agar baris akun hanya terkunci sebentar, lalu syaratnya diperiksa ulang di bawah kunci.
     *
     * @param  list<int>  $memberIds
     * @return array{expires_at: Carbon, issued: list<array{member: Member, password: string}>, skipped: list<array{member: Member, reason: PasswordSkipReason}>}
     */
    public function issuePasswords(array $memberIds, bool $reissue): array
    {
        $members = Member::query()->with(['user', 'workUnit'])->whereIn('id', $memberIds)->orderBy('member_number')->get();

        $prepared = [];
        foreach ($members as $member) {
            if (self::passwordSkipReason($member->user, $reissue) === null) {
                $prepared[$member->user_id] = self::hashedPassword();
            }
        }

        $expiresAt = self::passwordExpiry();

        return DB::transaction(function () use ($members, $prepared, $reissue, $expiresAt) {
            $users = User::query()->whereIn('id', $members->pluck('user_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $issued = [];
            $skipped = [];

            foreach ($members as $member) {
                /** @var User $user */
                $user = $users->get($member->user_id);
                $reason = self::passwordSkipReason($user, $reissue);

                if ($reason !== null) {
                    $skipped[] = ['member' => $member, 'reason' => $reason];

                    continue;
                }

                $new = $prepared[$user->id] ?? self::hashedPassword();
                $user->update(['password' => $new['hash'], 'must_change_password' => true, 'temporary_password_expires_at' => $expiresAt]);
                $this->revokeSessions($user);
                $this->audit->record('member.password_issued', $member, null, ['reissue' => $reissue]);
                $issued[] = ['member' => $member, 'password' => $new['password']];
            }

            return ['expires_at' => $expiresAt, 'issued' => $issued, 'skipped' => $skipped];
        }, attempts: 3);
    }

    /**
     * @return array{password: string, hash: string}
     */
    private static function hashedPassword(): array
    {
        $password = TemporaryPassword::generate();

        return ['password' => $password, 'hash' => Hash::make($password)];
    }

    private static function passwordExpiry(): Carbon
    {
        return now()->addDays((int) config('koperasi.member_password_days'));
    }

    private static function passwordSkipReason(User $user, bool $reissue): ?PasswordSkipReason
    {
        return match (true) {
            ! $user->is_active => PasswordSkipReason::AccountInactive,
            $user->accountStatus() === MemberAccountStatus::Activated => PasswordSkipReason::AlreadyActivated,
            $user->accountStatus() === MemberAccountStatus::Temporary && ! $reissue && ! $user->temporaryPasswordExpired() => PasswordSkipReason::AlreadyIssued,
            default => null,
        };
    }

    private function revokeSessions(User $user): void
    {
        if (config('session.driver') === 'database') {
            DB::table((string) config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }
}
