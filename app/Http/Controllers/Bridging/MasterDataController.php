<?php

namespace App\Http\Controllers\Bridging;

use App\Http\Controllers\Controller;
use App\Http\Resources\Bridging\BridgingRankResource;
use App\Http\Resources\Bridging\BridgingSatkerResource;
use App\Models\Rank;
use App\Models\Satker;
use App\Support\BridgingApi;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MasterDataController extends Controller
{
    /**
     * Master pangkat
     *
     * Semua pangkat, termasuk yang nonaktif. Ganti nama pangkat tidak mengubah `updated_at` anggota, jadi ambil
     * ulang daftar ini setiap sinkron. Cakupan: `members`.
     */
    public function ranks(Request $request): AnonymousResourceCollection
    {
        $ranks = Rank::query()->orderBy('sort_order')->orderBy('name')->get();
        BridgingApi::recordRows($request, $ranks->count());

        return BridgingRankResource::collection($ranks);
    }

    /**
     * Master satker
     *
     * Semua satuan kerja, termasuk yang nonaktif. Ambil ulang setiap sinkron. Cakupan: `members`.
     */
    public function satkers(Request $request): AnonymousResourceCollection
    {
        $satkers = Satker::query()->orderBy('name')->get();
        BridgingApi::recordRows($request, $satkers->count());

        return BridgingSatkerResource::collection($satkers);
    }
}
