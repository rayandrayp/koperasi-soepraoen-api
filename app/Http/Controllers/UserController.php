<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\User\ListUsersRequest;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Http\Support\ListQuery;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Akun staf (admin dan kasir). Akun anggota tidak tampil di sini dan dikelola lewat `/members`.
 */
class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    /**
     * Daftar akun staf
     */
    public function index(ListUsersRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', User::class);

        $search = $request->string('q')->trim()->value();
        $roles = $request->filled('role') ? [$request->string('role')->value()] : [Role::Admin->value, Role::Kasir->value];

        $query = User::query()
            ->role($roles)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('username', 'like', addcslashes($search, '%_\\').'%')))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return UserResource::collection(ListQuery::sort($query, $request, 'username')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah akun staf
     *
     * Password sementara hanya dikirim sekali di `meta.temporary_password`; pengguna wajib menggantinya
     * saat login pertama.
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        Gate::authorize('create', User::class);

        $result = $this->users->create(
            $request->string('username')->value(),
            $request->string('name')->value(),
            Role::from($request->string('role')->value()),
        );

        return (new UserResource($result['user']))
            ->additional(['meta' => ['temporary_password' => $result['password']]])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Detail akun staf
     */
    public function show(User $user): UserResource
    {
        Gate::authorize('view', User::class);

        return new UserResource($this->staff($user));
    }

    /**
     * Ubah akun staf
     *
     * Username tidak dapat diubah. Admin tidak dapat mengubah peran akunnya sendiri (422).
     * Menurunkan admin aktif terakhir ditolak `LAST_ADMIN_REQUIRED` (409).
     */
    public function update(UpdateUserRequest $request, User $user): UserResource
    {
        Gate::authorize('update', User::class);

        return new UserResource($this->users->update(
            $this->staff($user),
            $request->string('name')->value(),
            Role::from($request->string('role')->value()),
            $this->actor($request),
        ));
    }

    /**
     * Aktifkan akun staf
     */
    public function activate(Request $request, User $user): UserResource
    {
        Gate::authorize('update', User::class);

        return new UserResource($this->users->setActive($this->staff($user), true, $this->actor($request)));
    }

    /**
     * Nonaktifkan akun staf
     *
     * Sesi yang berjalan diakhiri. Ditolak bila akun sendiri (422), admin aktif terakhir
     * (`LAST_ADMIN_REQUIRED`, 409), atau masih punya shift terbuka (`USER_HAS_OPEN_SHIFT`, 409).
     */
    public function deactivate(Request $request, User $user): UserResource
    {
        Gate::authorize('update', User::class);

        return new UserResource($this->users->setActive($this->staff($user), false, $this->actor($request)));
    }

    /**
     * Reset password akun staf
     *
     * Menerbitkan password sementara (dikirim sekali) dan mengakhiri sesi akun itu. Tercatat di audit log.
     * Untuk akun sendiri gunakan `POST /auth/change-password` (422).
     */
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        Gate::authorize('update', User::class);

        $staff = $this->staff($user);

        return response()->json([
            'data' => [
                'username' => $staff->username,
                'temporary_password' => $this->users->resetPassword($staff, $this->actor($request)),
            ],
        ]);
    }

    private function staff(User $user): User
    {
        abort_unless($user->hasAnyRole([Role::Admin->value, Role::Kasir->value]), 404);

        return $user;
    }

    private function actor(Request $request): User
    {
        /** @var User $actor */
        $actor = $request->user();

        return $actor;
    }
}
