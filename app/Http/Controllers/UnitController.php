<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\MasterData\UnitRequest;
use App\Http\Resources\UnitResource;
use App\Http\Support\ListQuery;
use App\Models\Unit;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class UnitController extends Controller
{
    /**
     * Daftar satuan
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Unit::class);

        $query = Unit::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return UnitResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah satuan
     */
    public function store(UnitRequest $request): UnitResource
    {
        Gate::authorize('create', Unit::class);

        return new UnitResource(Unit::create($request->validated())->refresh());
    }

    /**
     * Ubah satuan
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(UnitRequest $request, Unit $unit): UnitResource
    {
        Gate::authorize('update', $unit);

        $unit->update($request->validated());

        return new UnitResource($unit);
    }
}
