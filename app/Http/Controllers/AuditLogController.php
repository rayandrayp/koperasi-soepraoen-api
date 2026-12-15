<?php

namespace App\Http\Controllers;

use App\Http\Requests\AuditLog\ListAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Http\Support\CsvExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\AuditLog;
use App\Support\AuditSubject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AuditLogController extends Controller
{
    /**
     * Daftar audit log
     *
     * Khusus admin, hanya baca. Terbaru di atas. Filter `action` menerima aksi persis atau awalan
     * yang diakhiri titik (`wallet.`). `auditable_type` memakai nama pendek yang sama dengan
     * `auditable.type` di respons. Membuka audit log tidak ikut dicatat.
     */
    public function index(ListAuditLogsRequest $request): AnonymousResourceCollection|StreamedResponse
    {
        Gate::authorize('viewAny', AuditLog::class);

        $action = $request->string('action')->trim()->value();

        $query = AuditLog::query()
            ->with('user')
            ->when($action !== '', fn ($q) => str_ends_with($action, '.')
                ? $q->where('action', 'like', addcslashes($action, '%_\\').'%')
                : $q->where('action', $action))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('auditable_type'), fn ($q) => $q
                ->whereIn('auditable_type', AuditSubject::storedTypes($request->string('auditable_type')->value()))
                ->where('auditable_id', $request->integer('auditable_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        $query = ListQuery::sort($query, $request, '-created_at');

        if (CsvExport::requested($request)) {
            return CsvExport::fromQuery($query, 'audit-log.csv', [
                'waktu' => fn (AuditLog $log) => $log->created_at,
                'aksi' => fn (AuditLog $log) => $log->action,
                'pengguna' => fn (AuditLog $log) => $log->user?->username,
                'objek' => fn (AuditLog $log) => AuditSubject::alias($log->auditable_type),
                'objek_id' => fn (AuditLog $log) => $log->auditable_id,
                'nilai_lama' => fn (AuditLog $log) => $log->old_values === null ? null : json_encode($log->old_values, JSON_UNESCAPED_UNICODE),
                'nilai_baru' => fn (AuditLog $log) => $log->new_values === null ? null : json_encode($log->new_values, JSON_UNESCAPED_UNICODE),
                'ip' => fn (AuditLog $log) => $log->ip_address,
            ]);
        }

        return AuditLogResource::collection($query->paginate(ListQuery::perPage($request)));
    }

    /**
     * Daftar jenis aksi audit
     *
     * Semua nilai `action` yang pernah tercatat, urut abjad; untuk pilihan filter.
     */
    public function actions(): JsonResponse
    {
        Gate::authorize('viewAny', AuditLog::class);

        /** @var list<string> $actions */
        $actions = AuditLog::query()->distinct()->orderBy('action')->pluck('action')->all();

        return response()->json([
            /** @var list<string> */
            'data' => $actions,
        ]);
    }
}
