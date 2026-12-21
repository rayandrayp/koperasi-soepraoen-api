<?php

namespace App\Http\Controllers;

use App\Http\Requests\AuditLog\ListAuditLogsRequest;
use App\Http\Resources\AuditLogResource;
use App\Http\Support\Export\Column;
use App\Http\Support\Export\Report;
use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\LocalDate;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\AuditSubject;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class AuditLogController extends Controller
{
    /**
     * Daftar audit log
     *
     * Khusus admin, hanya baca. Terbaru di atas. Filter `action` menerima aksi persis atau awalan
     * yang diakhiri titik (`wallet.`). `auditable_type` memakai nama pendek yang sama dengan
     * `auditable.type` di respons. Membuka audit log tidak ikut dicatat.
     */
    public function index(ListAuditLogsRequest $request): AnonymousResourceCollection|Response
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

        if ($format = ReportExport::requested($request)) {
            return Report::make('Log Audit', 'audit-log.csv')
                ->signer(ReportExport::boardTitle())
                ->dates($request->filled('from') ? $request->string('from')->value() : null, $request->filled('to') ? $request->string('to')->value() : null)
                ->filter('Aksi', $action !== '' ? $action : null)
                ->filter('Pengguna', $request->filled('user_id') ? (string) User::query()->whereKey($request->integer('user_id'))->value('username') : null)
                ->filter('Objek', $request->filled('auditable_type') ? $request->string('auditable_type')->value().' #'.$request->integer('auditable_id') : null)
                ->table('Log audit', [
                    Column::dateTime('waktu', 'Waktu', fn (AuditLog $log) => $log->created_at),
                    Column::code('aksi', 'Aksi', fn (AuditLog $log) => $log->action)->width(24),
                    Column::code('pengguna', 'Pengguna', fn (AuditLog $log) => $log->user?->username)->width(14),
                    Column::code('objek', 'Objek', fn (AuditLog $log) => AuditSubject::alias($log->auditable_type))->width(14),
                    Column::integer('objek_id', 'ID objek', fn (AuditLog $log) => $log->auditable_id)->width(9),
                    Column::text('nilai_lama', 'Nilai lama', fn (AuditLog $log) => $log->old_values === null ? null : json_encode($log->old_values, JSON_UNESCAPED_UNICODE))->width(40)->wrap(),
                    Column::text('nilai_baru', 'Nilai baru', fn (AuditLog $log) => $log->new_values === null ? null : json_encode($log->new_values, JSON_UNESCAPED_UNICODE))->width(40)->wrap(),
                    Column::code('ip', 'Alamat IP', fn (AuditLog $log) => $log->ip_address)->width(14),
                ], $query)
                ->download($request, $format);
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
