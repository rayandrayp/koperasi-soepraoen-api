<?php

namespace App\Http\Controllers;

use App\Enums\SalaryTopupStatus;
use App\Http\OpenApi\IdempotencyKeyHeader;
use App\Http\OpenApi\IdempotentReplayedHeader;
use App\Http\Requests\SalaryTopup\ConfirmSalaryTopupRequest;
use App\Http\Requests\SalaryTopup\ListSalaryTopupItemsRequest;
use App\Http\Requests\SalaryTopup\ListSalaryTopupsRequest;
use App\Http\Requests\SalaryTopup\StoreSalaryTopupRequest;
use App\Http\Resources\SalaryTopupBatchResource;
use App\Http\Resources\SalaryTopupItemResource;
use App\Http\Support\CsvExport;
use App\Http\Support\ListQuery;
use App\Models\SalaryTopupBatch;
use App\Models\User;
use App\Services\SalaryTopupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Top-up saldo potong gaji bulanan (admin).
 */
class SalaryTopupController extends Controller
{
    private const RELATIONS = ['creator', 'confirmer'];

    public function __construct(private readonly SalaryTopupService $topups) {}

    /**
     * Periode top-up
     *
     * Periode yang bisa dipilih (2 bulan lalu s.d. bulan depan) dan statusnya: `locked` bila batch utama sudah
     * dikonfirmasi (hanya batch susulan berlabel yang bisa diunggah), `draft` bila ada draft, atau `open`.
     */
    public function periods(): JsonResponse
    {
        Gate::authorize('viewAny', SalaryTopupBatch::class);

        $periods = SalaryTopupService::selectablePeriods();
        $batches = SalaryTopupBatch::query()->whereIn('period', $periods)->where('status', '!=', SalaryTopupStatus::Cancelled->value)->get();

        return response()->json([
            /**
             * `status`: `open`, `draft`, atau `locked`. `total_credited`: total saldo yang sudah dikredit untuk periode ini
             * (batch utama + susulan).
             *
             * @var list<array{period: string, period_name: string, status: 'open'|'draft'|'locked', total_credited: int, confirmed_batches: int}>
             */
            'data' => array_map(function (string $period) use ($batches) {
                $main = $batches->where('period', $period)->whereNull('label');
                $confirmed = $batches->where('period', $period)->where('status', SalaryTopupStatus::Confirmed);

                return [
                    'period' => $period,
                    'period_name' => SalaryTopupService::periodName($period),
                    'status' => $main->contains('status', SalaryTopupStatus::Confirmed) ? 'locked' : ($main->isNotEmpty() ? 'draft' : 'open'),
                    'total_credited' => (int) $confirmed->sum('total_credit'),
                    'confirmed_batches' => $confirmed->count(),
                ];
            }, $periods),
        ]);
    }

    /**
     * Riwayat batch top-up
     */
    public function index(ListSalaryTopupsRequest $request): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewAny', SalaryTopupBatch::class);

        $query = SalaryTopupBatch::query()
            ->with(self::RELATIONS)
            ->when($request->filled('period'), fn ($q) => $q->where('period', $request->string('period')->value()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        $query = ListQuery::sort($query, $request, '-created_at');

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, 'riwayat-potong-gaji.csv', [
                'id' => fn (SalaryTopupBatch $b) => $b->id,
                'periode' => fn (SalaryTopupBatch $b) => $b->period,
                'label' => fn (SalaryTopupBatch $b) => $b->label,
                'status' => fn (SalaryTopupBatch $b) => $b->status,
                'berkas' => fn (SalaryTopupBatch $b) => $b->original_filename,
                'baris_valid' => fn (SalaryTopupBatch $b) => $b->valid_rows,
                'baris_bermasalah' => fn (SalaryTopupBatch $b) => $b->invalid_rows,
                'total_kredit' => fn (SalaryTopupBatch $b) => $b->total_credit,
                'total_bermasalah' => fn (SalaryTopupBatch $b) => $b->total_invalid_amount,
                'dana_diterima' => fn (SalaryTopupBatch $b) => $b->funds_received,
                'diunggah_oleh' => fn (SalaryTopupBatch $b) => $b->creator->name,
                'diunggah' => fn (SalaryTopupBatch $b) => $b->created_at,
                'dikonfirmasi_oleh' => fn (SalaryTopupBatch $b) => $b->confirmer?->name,
                'dikonfirmasi' => fn (SalaryTopupBatch $b) => $b->confirmed_at,
            ]);
        }

        return SalaryTopupBatchResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Unggah batch top-up
     *
     * Membuat batch `draft` yang sudah divalidasi per baris; saldo belum berubah. Unggah ulang untuk periode
     * dan jenis yang sama membatalkan draft lama. Baris bermasalah: nomor anggota tidak dikenal, nominal tidak
     * valid, nomor ganda, anggota nonaktif, periode berbeda, atau anggota sudah dikredit periode ini.
     * Error: `PERIOD_ALREADY_CONFIRMED` (409) bila batch utama periode ini sudah dikonfirmasi (pakai `label`
     * untuk batch susulan).
     */
    public function store(StoreSalaryTopupRequest $request): JsonResponse
    {
        Gate::authorize('create', SalaryTopupBatch::class);

        /** @var User $user */
        $user = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('file');

        $batch = $this->topups->create($request->string('period')->value(), $request->label(), $file, $user);

        return (new SalaryTopupBatchResource($batch->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /**
     * Rekonsiliasi batch top-up
     */
    public function show(SalaryTopupBatch $salaryTopup): SalaryTopupBatchResource
    {
        Gate::authorize('view', $salaryTopup);

        return new SalaryTopupBatchResource($salaryTopup->load(self::RELATIONS));
    }

    /**
     * Baris batch top-up
     */
    public function items(ListSalaryTopupItemsRequest $request, SalaryTopupBatch $salaryTopup): AnonymousResourceCollection
    {
        Gate::authorize('view', $salaryTopup);

        $query = $salaryTopup->items()->getQuery()->reorder()->with('member')
            ->when($request->has('is_valid'), fn ($q) => $q->where('is_valid', $request->boolean('is_valid')))
            ->when($request->has('has_warnings'), fn ($q) => $request->boolean('has_warnings') ? $q->whereNotNull('warnings') : $q->whereNull('warnings'));

        return SalaryTopupItemResource::collection(ListQuery::sort($query, $request, 'row_number')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Unduh baris bermasalah (CSV)
     */
    public function invalidItems(SalaryTopupBatch $salaryTopup): Response
    {
        Gate::authorize('view', $salaryTopup);

        return response($this->topups->invalidItemsCsv($salaryTopup), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"potong-gaji-{$salaryTopup->period}-{$salaryTopup->id}-bermasalah.csv\"",
        ]);
    }

    /**
     * Konfirmasi batch top-up
     *
     * Wajib header `Idempotency-Key`. Mengkredit saldo setiap baris valid (`topup_salary`); baris bermasalah tidak
     * diproses. Pengulangan dengan key dan dana sama mengembalikan batch yang sama (200, `Idempotent-Replayed: true`).
     * Error: `RECONCILIATION_MISMATCH` (422, dana diterima < total kredit), `PERIOD_ALREADY_CONFIRMED` (409),
     * `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED` (409), `IMPORT_STALE` (409, data anggota berubah sejak unggah),
     * `IMPORT_EMPTY` (422).
     */
    #[IdempotencyKeyHeader]
    #[IdempotentReplayedHeader(200)]
    public function confirm(ConfirmSalaryTopupRequest $request, SalaryTopupBatch $salaryTopup): JsonResponse
    {
        Gate::authorize('update', $salaryTopup);

        /** @var User $user */
        $user = $request->user();

        [$batch, $replayed] = $this->topups->confirm($salaryTopup, $request->integer('funds_received'), $user, $request->idempotencyKey());

        return (new SalaryTopupBatchResource($batch->load(self::RELATIONS)))
            ->response()
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    /**
     * Batalkan batch top-up
     *
     * Hanya batch `draft`. Batch yang sudah dikonfirmasi tidak dapat dibatalkan; koreksi lewat penyesuaian saldo.
     */
    public function cancel(SalaryTopupBatch $salaryTopup): SalaryTopupBatchResource
    {
        Gate::authorize('update', $salaryTopup);

        return new SalaryTopupBatchResource($this->topups->cancel($salaryTopup)->load(self::RELATIONS));
    }
}
