<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\MasterData\RankRequest;
use App\Http\Resources\RankResource;
use App\Http\Support\ListQuery;
use App\Models\Rank;
use App\Services\AuditLogger;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class RankController extends Controller
{
    /**
     * Daftar pangkat
     *
     * Bawaan urut `sort_order` (urutan dropdown USIPA).
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Rank::class);

        $query = Rank::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return RankResource::collection(ListQuery::sort($query, $request, 'sort_order')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah pangkat
     */
    public function store(RankRequest $request): RankResource
    {
        Gate::authorize('create', Rank::class);

        return new RankResource(Rank::create($request->validated())->refresh());
    }

    /**
     * Ubah pangkat
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`. Perubahan `credit_limit` dicatat di log audit.
     */
    public function update(RankRequest $request, Rank $rank, AuditLogger $audit): RankResource
    {
        Gate::authorize('update', $rank);

        $oldLimit = $rank->credit_limit;
        $rank->update($request->validated());

        if ($rank->wasChanged('credit_limit')) {
            $audit->record('rank.credit_limit_changed', $rank, ['credit_limit' => $oldLimit], ['credit_limit' => $rank->credit_limit]);
        }

        return new RankResource($rank);
    }
}
