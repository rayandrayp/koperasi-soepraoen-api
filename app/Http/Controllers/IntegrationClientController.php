<?php

namespace App\Http\Controllers;

use App\Enums\BridgingScope;
use App\Enums\IntegrationClientStatus;
use App\Http\Requests\IntegrationClient\IssueIntegrationTokenRequest;
use App\Http\Requests\IntegrationClient\ListIntegrationAccessLogsRequest;
use App\Http\Requests\IntegrationClient\StoreIntegrationClientRequest;
use App\Http\Requests\IntegrationClient\UpdateIntegrationClientRequest;
use App\Http\Resources\IntegrationAccessLogResource;
use App\Http\Resources\IntegrationClientResource;
use App\Http\Resources\IntegrationTokenResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\IntegrationAccessLog;
use App\Models\IntegrationClient;
use App\Services\IntegrationClientService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Klien integrasi API bridging (PUSKOPAD) dan tokennya. Khusus admin; perubahan tercatat di audit log.
 */
class IntegrationClientController extends Controller
{
    public function __construct(private readonly IntegrationClientService $clients) {}

    /**
     * Daftar klien integrasi
     *
     * Termasuk tokennya; `expires_soon` menandai token yang perlu diganti.
     */
    public function index(): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', IntegrationClient::class);

        return IntegrationClientResource::collection(IntegrationClient::query()->with('tokens')->orderBy('name')->get());
    }

    /**
     * Tambah klien integrasi
     *
     * Klien baru belum punya token; buat lewat `POST /integration-clients/{id}/tokens`.
     */
    public function store(StoreIntegrationClientRequest $request): JsonResponse
    {
        Gate::authorize('create', IntegrationClient::class);

        /** @var list<string> $ips */
        $ips = $request->input('allowed_ips', []);
        $client = $this->clients->create(
            $request->string('name')->value(),
            $ips,
            $request->filled('environment_note') ? $request->string('environment_note')->value() : null,
            $request->user()?->id,
        );

        return (new IntegrationClientResource($client->load('tokens')))->response()->setStatusCode(201);
    }

    /**
     * Detail klien integrasi
     *
     * Termasuk token aktifnya (tanpa teks token).
     */
    public function show(IntegrationClient $integrationClient): IntegrationClientResource
    {
        Gate::authorize('view', IntegrationClient::class);

        return new IntegrationClientResource($integrationClient->load('tokens'));
    }

    /**
     * Ubah klien integrasi
     *
     * `status: revoked` menolak semua akses klien dan menghapus semua tokennya; mengaktifkan kembali tidak
     * menghidupkan token lama.
     */
    public function update(UpdateIntegrationClientRequest $request, IntegrationClient $integrationClient): IntegrationClientResource
    {
        Gate::authorize('update', IntegrationClient::class);

        /** @var array{name?: string, environment_note?: string|null, allowed_ips?: list<string>} $changes */
        $changes = $request->safe()->except('status');
        if ($request->filled('status')) {
            $changes['status'] = IntegrationClientStatus::from($request->string('status')->value());
        }

        return new IntegrationClientResource($this->clients->update($integrationClient, $changes)->load('tokens'));
    }

    /**
     * Buat token klien integrasi
     *
     * Teks token hanya dikirim sekali di `meta.token`; simpan di tempat aman lalu serahkan lewat saluran aman.
     * Bentuk token `<id>|<prefix>…` dengan prefix lingkungan (`rstdev_` atau `rstprod_`); pemanggil mengirim teks utuh.
     * Error: `VALIDATION_FAILED` bila klien dicabut.
     */
    public function issueToken(IssueIntegrationTokenRequest $request, IntegrationClient $integrationClient): JsonResponse
    {
        Gate::authorize('update', IntegrationClient::class);

        /** @var list<string> $scopes */
        $scopes = $request->input('scopes', []);
        $token = $this->clients->issueToken(
            $integrationClient,
            $request->string('name')->value(),
            array_map(fn (string $s) => BridgingScope::from($s), $scopes),
            $request->filled('expires_in_days') ? $request->integer('expires_in_days') : null,
        );

        return (new IntegrationTokenResource($token->accessToken))
            ->additional(['meta' => [
                /** Teks token untuk header `Authorization: Bearer …`; tidak dapat dilihat lagi. */
                'token' => $token->plainTextToken,
            ]])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Cabut token klien integrasi
     */
    public function revokeToken(IntegrationClient $integrationClient, int $token): Response
    {
        Gate::authorize('update', IntegrationClient::class);

        $this->clients->revokeToken($integrationClient, $integrationClient->tokens()->whereKey($token)->firstOrFail());

        return response()->noContent();
    }

    /**
     * Log akses API bridging
     *
     * Setiap panggilan ke `/api/bridging/v1`, terbaru di atas, termasuk yang ditolak. Filter
     * `unauthenticated=true` menampilkan panggilan tanpa token sah. Log lebih tua dari `BRIDGING_LOG_KEEP_DAYS`
     * dihapus otomatis.
     */
    public function accessLogs(ListIntegrationAccessLogsRequest $request): AnonymousResourceCollection|HttpResponse
    {
        Gate::authorize('viewAny', IntegrationClient::class);

        $path = $request->string('path')->trim()->value();
        $query = IntegrationAccessLog::query()
            ->with('client')
            ->when($request->filled('integration_client_id'), fn ($q) => $q->where('integration_client_id', $request->integer('integration_client_id')))
            ->when($request->boolean('unauthenticated'), fn ($q) => $q->whereNull('integration_client_id'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->integer('status')))
            ->when($path !== '', fn ($q) => $q->where('path', 'like', addcslashes($path, '%_\\').'%'))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        $query = ListQuery::sort($query, $request, '-created_at');

        if ($format = ReportExport::requested($request)) {
            return Report::make('Log Akses Integrasi', 'log-akses-integrasi.csv')
                ->signer(ReportExport::boardTitle())
                ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
                ->filter('Klien', $request->filled('integration_client_id') ? (string) IntegrationClient::query()->whereKey($request->integer('integration_client_id'))->value('name') : null)
                ->filter('Tanpa token sah', $request->boolean('unauthenticated') ? 'Ya' : null)
                ->filter('Status', $request->filled('status') ? (string) $request->integer('status') : null)
                ->filter('Path', $path !== '' ? $path : null)
                ->table('Log akses', [
                    Column::dateTime('waktu', 'Waktu', fn (IntegrationAccessLog $log) => $log->created_at),
                    Column::text('klien', 'Klien', fn (IntegrationAccessLog $log) => $log->client?->name)->width(18),
                    Column::code('metode', 'Metode', fn (IntegrationAccessLog $log) => $log->method)->width(8),
                    Column::code('path', 'Path', fn (IntegrationAccessLog $log) => $log->path)->width(30),
                    Column::text('query', 'Parameter', fn (IntegrationAccessLog $log) => $log->query === null ? null : json_encode($log->query, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))->width(24)->wrap(),
                    Column::integer('status', 'Status', fn (IntegrationAccessLog $log) => $log->status)->width(8),
                    Column::integer('baris', 'Baris', fn (IntegrationAccessLog $log) => $log->rows)->width(8),
                    Column::integer('durasi_ms', 'Durasi (ms)', fn (IntegrationAccessLog $log) => $log->duration_ms)->width(10),
                    Column::code('ip', 'Alamat IP', fn (IntegrationAccessLog $log) => $log->ip)->width(14),
                    Column::code('request_id', 'Request ID', fn (IntegrationAccessLog $log) => $log->request_id)->width(20),
                ], $query)
                ->download($request, $format);
        }

        return IntegrationAccessLogResource::collection($query->paginate(ListQuery::perPage($request)));
    }
}
