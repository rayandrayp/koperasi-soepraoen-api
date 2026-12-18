<?php

namespace App\Http\Controllers;

use App\Enums\CashShiftStatus;
use App\Enums\Role;
use App\Http\Requests\Shift\CloseShiftRequest;
use App\Http\Requests\Shift\ListShiftsRequest;
use App\Http\Requests\Shift\OpenShiftRequest;
use App\Http\Resources\CashShiftResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Labels;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\CashShift;
use App\Models\User;
use App\Services\CashShiftService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class CashShiftController extends Controller
{
    public function __construct(private readonly CashShiftService $shifts) {}

    /**
     * Daftar shift
     *
     * Kasir hanya melihat shift miliknya; admin melihat semua dan dapat memfilter `user_id`.
     */
    public function index(ListShiftsRequest $request): AnonymousResourceCollection|Response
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

        if ($format = ReportExport::requested($request)) {
            return Report::make('Laporan Shift Kasir', 'shift.csv')
                ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
                ->filter('Kasir', $userId !== null ? (string) User::query()->whereKey($userId)->value('name') : null)
                ->filter('Status', $request->filled('status') ? Labels::value(CashShiftStatus::class, $request->string('status')->value()) : null)
                ->table('Shift', [
                    Column::integer('id', 'ID', fn (CashShift $s) => $s->id)->width(7),
                    Column::text('kasir', 'Kasir', fn (CashShift $s) => $s->user->name)->width(18),
                    Column::text('status', 'Status', fn (CashShift $s) => $s->status)->width(9),
                    Column::dateTime('dibuka', 'Dibuka', fn (CashShift $s) => $s->opened_at),
                    Column::dateTime('ditutup', 'Ditutup', fn (CashShift $s) => $s->closed_at),
                    Column::text('ditutup_oleh', 'Ditutup oleh', fn (CashShift $s) => $s->closer?->name)->width(16),
                    Column::money('kas_awal', 'Kas awal', fn (CashShift $s) => $s->opening_cash)->withTotal(),
                    Column::money('kas_seharusnya', 'Kas seharusnya', fn (CashShift $s) => $s->expected_cash)->withTotal(),
                    Column::money('kas_fisik', 'Kas fisik', fn (CashShift $s) => $s->counted_cash)->withTotal(),
                    Column::money('selisih', 'Selisih', fn (CashShift $s) => $s->cash_difference)->withTotal(),
                    Column::text('catatan', 'Catatan', fn (CashShift $s) => $s->closing_note)->width(28)->wrap(),
                ], $query)
                ->note('Selisih = kas fisik − kas seharusnya; negatif berarti kas kurang.')
                ->download($request, $format);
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
