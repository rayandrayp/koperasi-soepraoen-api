<?php

namespace App\Http\Controllers;

use App\Http\Requests\MasterData\CategoryRequest;
use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Resources\MasterDataResource;
use App\Http\Support\ListQuery;
use App\Models\Category;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class CategoryController extends Controller
{
    /**
     * Daftar kategori produk
     */
    public function index(ListMasterDataRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Category::class);

        $query = Category::query()
            ->when($request->filled('q'), fn ($q) => $q->where('name', 'like', '%'.$request->string('q').'%'))
            ->when($request->has('is_active'), fn ($q) => $q->where('is_active', $request->boolean('is_active')));

        return MasterDataResource::collection(ListQuery::sort($query, $request, 'name')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Tambah kategori
     */
    public function store(CategoryRequest $request): MasterDataResource
    {
        Gate::authorize('create', Category::class);

        return new MasterDataResource(Category::create($request->validated())->refresh());
    }

    /**
     * Ubah kategori
     *
     * Tidak ada hapus; nonaktifkan dengan `is_active: false`.
     */
    public function update(CategoryRequest $request, Category $category): MasterDataResource
    {
        Gate::authorize('update', $category);

        $category->update($request->validated());

        return new MasterDataResource($category);
    }
}
