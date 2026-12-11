<?php

namespace App\Http\Controllers;

use App\Enums\MemberStatus;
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
    public function __construct(private readonly MemberService $members) {}

    /**
     * Daftar anggota
     */
    public function index(ListMembersRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Member::class);

        $search = $request->string('q')->trim()->value();

        $query = Member::query()
            ->with(['workUnit', 'user', 'wallet'])
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('member_number', 'like', mb_strtoupper($search).'%')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('work_unit_id'), fn ($q) => $q->where('work_unit_id', $request->integer('work_unit_id')));

        return MemberResource::collection(ListQuery::sort($query, $request, 'member_number')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah anggota
     *
     * Nomor anggota dibuat otomatis. Akun login dibuat dengan username = nomor anggota dan
     * password sementara yang hanya dikirim sekali di `meta.temporary_password`; anggota wajib menggantinya saat login pertama.
     * Simpanan pokok pendaftaran (`SAVINGS_PRINCIPAL_AMOUNT`) langsung tercatat di simpanan anggota.
     */
    public function store(StoreMemberRequest $request): JsonResponse
    {
        Gate::authorize('create', Member::class);

        /** @var array{name: string, work_unit_id: int, phone?: string|null, joined_at: string, salary_deduction_amount: int} $data */
        $data = $request->validated();
        $result = $this->members->create($data, recordPrincipal: true);

        return (new MemberResource($result['member']->load(['workUnit', 'user', 'wallet'])))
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

        return new MemberResource($member->load(['workUnit', 'user', 'wallet']));
    }

    /**
     * Ubah data anggota
     */
    public function update(UpdateMemberRequest $request, Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->update($member, $request->validated())->load(['workUnit', 'user', 'wallet']));
    }

    /**
     * Aktifkan anggota
     */
    public function activate(Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->setStatus($member, MemberStatus::Active)->load(['workUnit', 'user', 'wallet']));
    }

    /**
     * Nonaktifkan anggota
     *
     * Akun login ikut dinonaktifkan dan sesi yang sedang berjalan diakhiri.
     */
    public function deactivate(Member $member): MemberResource
    {
        Gate::authorize('update', $member);

        return new MemberResource($this->members->setStatus($member, MemberStatus::Inactive)->load(['workUnit', 'user', 'wallet']));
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
}
