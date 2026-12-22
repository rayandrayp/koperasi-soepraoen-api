<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\MasterData\SatkerRequest;
use App\Http\Resources\MasterDataResource;
use App\Http\Support\ListQuery;
use App\Models\Satker;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SatkerController extends Controller
{
    /**
     * Daftar satker
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Satker::class);

        $query = Satker::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return MasterDataResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah satker
     */
    public function store(SatkerRequest $request): MasterDataResource
    {
        Gate::authorize('create', Satker::class);

        return new MasterDataResource(Satker::create($request->validated())->refresh());
    }

    /**
     * Ubah satker
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(SatkerRequest $request, Satker $satker): MasterDataResource
    {
        Gate::authorize('update', $satker);

        $satker->update($request->validated());

        return new MasterDataResource($satker);
    }
}
