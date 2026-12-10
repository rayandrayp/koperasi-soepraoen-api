<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\MasterData\WorkUnitRequest;
use App\Http\Resources\MasterDataResource;
use App\Http\Support\ListQuery;
use App\Models\WorkUnit;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class WorkUnitController extends Controller
{
    /**
     * Daftar unit kerja
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', WorkUnit::class);

        $query = WorkUnit::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return MasterDataResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah unit kerja
     */
    public function store(WorkUnitRequest $request): MasterDataResource
    {
        Gate::authorize('create', WorkUnit::class);

        return new MasterDataResource(WorkUnit::create($request->validated())->refresh());
    }

    /**
     * Ubah unit kerja
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(WorkUnitRequest $request, WorkUnit $workUnit): MasterDataResource
    {
        Gate::authorize('update', $workUnit);

        $workUnit->update($request->validated());

        return new MasterDataResource($workUnit);
    }
}
