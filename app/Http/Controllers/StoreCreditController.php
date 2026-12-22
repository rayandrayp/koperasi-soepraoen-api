<?php

namespace App\Http\Controllers;

use App\Enums\StoreCreditStatus;
use App\Http\Requests\StoreCredit\ListStoreCreditsRequest;
use App\Http\Resources\StoreCreditResource;
use App\Http\Resources\StoreCreditSummaryResource;
use App\Http\Support\ListQuery;
use App\Models\Member;
use App\Models\StoreCredit;
use App\Services\SavingsLoanPeriods;
use App\Services\StoreCreditService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Kredit belanja potong gaji (admin): daftar kredit, rincian angsuran, dan limit anggota.
 * Kredit dibuat kasir lewat QR tagihan `credit` yang disetujui anggota (`POST /pos-bills`, `POST /sales`).
 */
class StoreCreditController extends Controller
{
    public function __construct(private readonly StoreCreditService $credits) {}

    /**
     * Daftar kredit belanja
     */
    public function index(ListStoreCreditsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', StoreCredit::class);

        $search = $request->string('q')->trim()->value();
        $cutoff = SavingsLoanPeriods::overdueCutoff();
        $overdue = fn ($q) => $q->whereNull('paid_at')->where('period', '<', $cutoff);
        $query = StoreCredit::query()
            ->with(['member', 'sale', 'installments'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()))
            ->when($request->filled('member_id'), fn ($q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->has('overdue'), fn ($q) => $request->boolean('overdue')
                ? $q->where('status', StoreCreditStatus::Active)->whereHas('installments', $overdue)
                : $q->where(fn ($q) => $q->where('status', '!=', StoreCreditStatus::Active->value)->orWhereDoesntHave('installments', $overdue)))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('number', 'like', mb_strtoupper($search).'%')
                ->orWhereHas('member', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')->orWhere('member_number', 'like', $search.'%'))));

        return StoreCreditResource::collection(ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Detail kredit belanja
     *
     * Termasuk jadwal angsuran.
     */
    public function show(StoreCredit $storeCredit): StoreCreditResource
    {
        Gate::authorize('view', $storeCredit);

        return new StoreCreditResource($storeCredit->load(['member', 'sale', 'installments']));
    }

    /**
     * Limit kredit anggota
     *
     * Limit efektif (batas khusus anggota → batas pangkat → batas bawaan), terpakai, sisa, dan status tunggakan.
     * Ubah batas lewat `PUT /members/{id}` atau `PUT /ranks/{id}` (`credit_limit`).
     */
    public function member(Member $member): StoreCreditSummaryResource
    {
        Gate::authorize('viewAny', StoreCredit::class);

        return new StoreCreditSummaryResource($this->credits->overview($member->load('rank')));
    }
}
