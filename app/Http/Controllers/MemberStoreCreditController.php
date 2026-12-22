<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Requests\StoreCredit\ListMyStoreCreditsRequest;
use App\Http\Resources\StoreCreditResource;
use App\Http\Resources\StoreCreditSummaryResource;
use App\Http\Support\ListQuery;
use App\Models\Member;
use App\Models\StoreCredit;
use App\Models\User;
use App\Services\StoreCreditService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Kredit belanja milik anggota yang sedang masuk (aplikasi anggota).
 */
class MemberStoreCreditController extends Controller
{
    public function __construct(private readonly StoreCreditService $credits) {}

    /**
     * Limit kredit saya
     *
     * Limit, terpakai, sisa, status tunggakan, pilihan tenor, dan persen jasa. Kredit dipakai di kasir lewat QR tagihan
     * `credit` (`GET /me/pos-bills/{code}`, lalu setujui dengan PIN dan tenor).
     */
    public function summary(Request $request): StoreCreditSummaryResource
    {
        return new StoreCreditSummaryResource($this->credits->overview($this->member($request)->load('rank')));
    }

    /**
     * Kredit belanja saya
     */
    public function index(ListMyStoreCreditsRequest $request): AnonymousResourceCollection
    {
        $query = StoreCredit::query()->with(['sale', 'installments'])->where('member_id', $this->member($request)->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        return StoreCreditResource::collection(ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Detail kredit belanja saya
     *
     * Termasuk jadwal angsuran dan riwayat pembayaran.
     */
    public function show(Request $request, StoreCredit $storeCredit): StoreCreditResource
    {
        abort_unless($storeCredit->member_id === $this->member($request)->id, 404);

        return new StoreCreditResource($storeCredit->load(['sale', 'installments', 'payments.installments']));
    }

    private function member(Request $request): Member
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->hasRole(Role::Anggota->value) && $user->member !== null, 403);

        return $user->member;
    }
}
