<?php

namespace App\Http\Controllers;

use App\Enums\MemberAccountStatus;
use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\PasswordSkipReason;
use App\Http\Requests\Member\ChangeMembershipStatusRequest;
use App\Http\Requests\Member\IssuePasswordsRequest;
use App\Http\Requests\Member\ListMembersRequest;
use App\Http\Requests\Member\StoreMemberRequest;
use App\Http\Requests\Member\UpdateMemberRequest;
use App\Http\Resources\MemberResource;
use App\Http\Support\ListQuery;
use App\Models\Member;
use App\Services\MemberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class MemberController extends Controller
{
    private const RELATIONS = ['workUnit', 'rank', 'satker', 'user', 'wallet'];

    public function __construct(private readonly MemberService $members) {}

    /**
     * Daftar anggota
     */
    public function index(ListMembersRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Member::class);

        $search = $request->string('q')->trim()->value();

        $query = Member::query()
            ->with(self::RELATIONS)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('member_number', 'like', $search.'%')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('membership_status'), fn ($q) => $q->where('membership_status', $request->string('membership_status')->value()))
            ->when($request->enum('account_status', MemberAccountStatus::class), fn ($q, MemberAccountStatus $status) => $q->whereHas('user', fn ($q) => match ($status) {
                MemberAccountStatus::NoPassword => $q->whereNull('password'),
                MemberAccountStatus::Temporary => $q->whereNotNull('password')->where('must_change_password', true),
                MemberAccountStatus::Activated => $q->whereNotNull('password')->where('must_change_password', false),
            }))
            ->when($request->filled('work_unit_id'), fn ($q) => $q->where('work_unit_id', $request->integer('work_unit_id')))
            ->when($request->filled('rank_id'), fn ($q) => $q->where('rank_id', $request->integer('rank_id')))
            ->when($request->filled('satker_id'), fn ($q) => $q->where('satker_id', $request->integer('satker_id')));

        return MemberResource::collection(ListQuery::sort($query, $request, 'member_number')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah anggota
     *
     * `member_number` diisi NRP/NIP/No Anggota USIPA. Akun login dibuat dengan username = NRP dan
     * password sementara yang hanya dikirim sekali di `meta.temporary_password`; anggota wajib menggantinya saat login pertama.
     * Simpanan pokok pendaftaran (`SAVINGS_PRINCIPAL_AMOUNT`) langsung tercatat di simpanan anggota.
     */
    public function store(StoreMemberRequest $request): JsonResponse
    {
        Gate::authorize('create', Member::class);

        /** @var array{member_number: string, name: string, work_unit_id: int, usipa_customer_id?: string|null, rank_id?: int|null, satker_id?: int|null, phone?: string|null, joined_at: string, salary_deduction_amount: int, credit_limit?: int|null} $data */
        $data = $request->validated();
        $result = $this->members->create($data, recordPrincipal: true);

        return (new MemberResource($result['member']->load(self::RELATIONS)))
            ->additional(['meta' => ['temporary_password' => $result['password']]])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Detail anggota
     */
    public function show(Member $member): MemberResource
    {
        Gate::authorize('view', $member);

        return new MemberResource($member->load(self::RELATIONS));
    }

    /**
     * Ubah data anggota
     *
     * NRP (`member_number`) yang diubah ikut mengganti username login dan tercatat di audit log.
     */
    public function update(UpdateMemberRequest $request, Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->update($member, $request->validated())->load(self::RELATIONS));
    }

    /**
     * Aktifkan anggota
     *
     * Ditolak `MEMBER_DECEASED` bila status keanggotaan Meninggal Dunia.
     */
    public function activate(Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->setStatus($member, MemberStatus::Active)->load(self::RELATIONS));
    }

    /**
     * Nonaktifkan anggota
     *
     * Akun login ikut dinonaktifkan dan sesi yang sedang berjalan diakhiri.
     */
    public function deactivate(Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->setStatus($member, MemberStatus::Inactive)->load(self::RELATIONS));
    }

    /**
     * Ubah status keanggotaan
     *
     * Status keanggotaan USIPA (Aktif/Mutasi/Pensiun/Meninggal Dunia), terpisah dari status akun. Meninggal Dunia
     * sekaligus menonaktifkan akun dan mengakhiri sesinya; status lain tidak mengubah akun. Tercatat di audit log beserta alasan.
     */
    public function changeMembershipStatus(ChangeMembershipStatusRequest $request, Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        $member = $this->members->setMembershipStatus(
            $member,
            MembershipStatus::from($request->string('membership_status')->value()),
            $request->string('reason')->trim()->value(),
        );

        return new MemberResource($member->load(self::RELATIONS));
    }

    /**
     * Reset password anggota
     *
     * Menerbitkan password sementara (dikirim sekali) dan mengakhiri sesi anggota. Tercatat di audit log.
     */
    public function resetPassword(Member $member): JsonResponse
    {
        Gate::authorize('update', $member);

        return response()->json([
            'data' => [
                'member_number' => $member->member_number,
                'temporary_password' => $this->members->resetPassword($member),
            ],
        ]);
    }

    /**
     * Terbitkan password sementara massal
     *
     * Untuk anggota yang akunnya belum pernah dipakai (mis. hasil impor), paling banyak 50 anggota per permintaan;
     * satu permintaan bisa memakan belasan detik. Password hanya dikirim sekali. Bila respons tidak diterima, ulangi
     * dengan `reissue: true`: password sebelumnya langsung tidak berlaku.
     *
     * Dilewati (`skipped`): akun nonaktif, akun yang passwordnya sudah diganti anggota, dan tanpa `reissue` juga akun
     * yang password sementaranya masih berlaku. Tercatat di audit log per anggota, tanpa password.
     *
     * @response array{data: array{expires_at: string, issued: list<array{member_id: int, member_number: string, name: string, work_unit: string, temporary_password: string}>, skipped: list<array{member_id: int, member_number: string, name: string, reason: PasswordSkipReason}>}}
     */
    public function issuePasswords(IssuePasswordsRequest $request): JsonResponse
    {
        Gate::authorize('update', Member::class);

        $result = $this->members->issuePasswords(
            array_values(array_map(intval(...), $request->array('member_ids'))),
            $request->boolean('reissue'),
        );

        return response()->json([
            'data' => [
                'expires_at' => $result['expires_at']->toIso8601String(),
                'issued' => array_map(fn (array $row) => [
                    'member_id' => $row['member']->id,
                    'member_number' => $row['member']->member_number,
                    'name' => $row['member']->name,
                    'work_unit' => $row['member']->workUnit->name,
                    'temporary_password' => $row['password'],
                ], $result['issued']),
                'skipped' => array_map(fn (array $row) => [
                    'member_id' => $row['member']->id,
                    'member_number' => $row['member']->member_number,
                    'name' => $row['member']->name,
                    'reason' => $row['reason'],
                ], $result['skipped']),
            ],
        ]);
    }
}
