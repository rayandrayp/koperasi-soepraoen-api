<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\Shift\CloseShiftRequest;
use App\Http\Requests\Shift\ListShiftsRequest;
use App\Http\Requests\Shift\OpenShiftRequest;
use App\Http\Resources\CashShiftResource;
use App\Http\Support\CsvExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\CashShift;
use App\Models\User;
use App\Services\CashShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CashShiftController extends Controller
{
    public function __construct(private readonly CashShiftService $shifts) {}

    /**
     * Daftar shift
     *
     * Kasir hanya melihat shift miliknya; admin melihat semua dan dapat memfilter `user_id`.
     */
    public function index(ListShiftsRequest $request): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewAny', CashShift::class);

        /** @var User $user */
        $user = $request->user();
        $userId = $user->hasRole(Role::Admin->value) ? ($request->filled('user_id') ? $request->integer('user_id') : null) : $user->id;

        $query = CashShift::query()
            ->with(['user', 'closer'])
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('from'), fn ($q) => $q->where('opened_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('opened_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        $query = ListQuery::sort($query, $request, '-opened_at');

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, 'shift.csv', [
                'id' => fn (CashShift $s) => $s->id,
                'kasir' => fn (CashShift $s) => $s->user->name,
                'status' => fn (CashShift $s) => $s->status,
                'dibuka' => fn (CashShift $s) => $s->opened_at,
                'ditutup' => fn (CashShift $s) => $s->closed_at,
                'ditutup_oleh' => fn (CashShift $s) => $s->closer?->name,
                'kas_awal' => fn (CashShift $s) => $s->opening_cash,
                'kas_seharusnya' => fn (CashShift $s) => $s->expected_cash,
                'kas_fisik' => fn (CashShift $s) => $s->counted_cash,
                'selisih' => fn (CashShift $s) => $s->cash_difference,
                'catatan' => fn (CashShift $s) => $s->closing_note,
            ]);
        }

        return CashShiftResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Buka shift
     *
     * Wajib sebelum berjualan. Satu pengguna hanya boleh punya satu shift terbuka:
     * `SHIFT_ALREADY_OPEN` (409).
     */
    public function store(OpenShiftRequest $request): JsonResponse
    {
        Gate::authorize('create', CashShift::class);

        /** @var User $user */
        $user = $request->user();
        $shift = $this->shifts->open($user, $request->integer('opening_cash'));

        return $this->present($shift)->response()->setStatusCode(201);
    }

    /**
     * Shift aktif saya
     *
     * Shift terbuka milik pengguna beserta ringkasannya, atau `data: null` bila belum membuka shift.
     */
    public function current(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', CashShift::class);

        /** @var User $user */
        $user = $request->user();
        $shift = $this->shifts->currentFor($user);

        return $shift === null ? new JsonResponse(['data' => null]) : $this->present($shift)->response();
    }

    /**
     * Detail shift
     */
    public function show(CashShift $shift): CashShiftResource
    {
        Gate::authorize('view', $shift);

        return $this->present($shift);
    }

    /**
     * Tutup shift
     *
     * Kasir mengisi hitungan kas fisik; kas seharusnya dan selisih dihitung server. Keranjang tertahan
     * di shift ini dihapus. Admin boleh menutup shift kasir lain (tercatat di audit log).
     * Error: `SHIFT_CLOSED` (409).
     */
    public function close(CloseShiftRequest $request, CashShift $shift): CashShiftResource
    {
        Gate::authorize('close', $shift);

        /** @var User $user */
        $user = $request->user();
        $note = $request->validated('note');
        $closed = $this->shifts->close($shift, $request->integer('counted_cash'), is_string($note) ? $note : null, $user);

        return $this->present($closed);
    }

    private function present(CashShift $shift): CashShiftResource
    {
        return (new CashShiftResource($shift->load(['user', 'closer'])))->withSummary($this->shifts->summarize($shift));
    }
}
