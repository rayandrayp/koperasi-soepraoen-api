<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\Supplier\SupplierRequest;
use App\Http\Resources\SupplierResource;
use App\Http\Support\ListQuery;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class SupplierController extends Controller
{
    /**
     * Daftar supplier
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Supplier::class);

        $query = Supplier::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return SupplierResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah supplier
     */
    public function store(SupplierRequest $request): JsonResponse
    {
        Gate::authorize('create', Supplier::class);

        return (new SupplierResource(Supplier::create($request->validated())->refresh()))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Ubah supplier
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(SupplierRequest $request, Supplier $supplier): SupplierResource
    {
        Gate::authorize('update', $supplier);

        $supplier->update($request->validated());

        return new SupplierResource($supplier);
    }
}
