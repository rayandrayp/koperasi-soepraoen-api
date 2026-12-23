<?php

namespace App\Http\Controllers\Bridging;

use App\Enums\MembershipStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Bridging\BridgingMemberResource;
use App\Models\Member;
use App\Support\BridgingApi;
use App\Support\SyncCursor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class MemberController extends Controller
{
    /**
     * Daftar anggota (sinkron bertahap)
     *
     * Urut `updated_at, id`. Sinkron pertama tanpa `updated_since`; ikuti `meta.next_cursor` sampai
     * `meta.has_more` false. Simpan `meta.server_time` dari **halaman pertama** sebagai `updated_since` sinkron
     * berikutnya. `server_time` dimundurkan 5 menit, jadi sebagian baris terkirim ulang; simpan dengan upsert per `id`.
     * Cakupan: `members`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            /** Hanya baris yang berubah pada/sesudah waktu ini (ISO 8601). Isi dengan `meta.server_time` halaman pertama sinkron sebelumnya. */
            'updated_since' => ['sometimes', 'date'],
            /** `meta.next_cursor` dari halaman sebelumnya; kirim ulang filter yang sama. */
            'cursor' => ['sometimes', 'string', 'max:200'],
            /** Baris per halaman; bawaan 100. */
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.SyncCursor::MAX_LIMIT],
            'membership_status' => ['sometimes', Rule::enum(MembershipStatus::class)],
        ]);
        $serverTime = now()->subMinutes(SyncCursor::OVERLAP_MINUTES)->toIso8601ZuluString();
        $query = Member::query()
            ->with(['rank', 'satker', 'workUnit'])
            ->when($request->filled('membership_status'), fn ($q) => $q->where('membership_status', $request->string('membership_status')->value()));

        $page = SyncCursor::page(
            $query,
            $request->filled('updated_since') ? $request->string('updated_since')->value() : null,
            $request->filled('cursor') ? $request->string('cursor')->value() : null,
            $request->filled('limit') ? $request->integer('limit') : SyncCursor::DEFAULT_LIMIT,
        );
        BridgingApi::recordRows($request, $page['items']->count());

        return BridgingMemberResource::collection($page['items'])->additional(['meta' => [
            /** Kirim sebagai `cursor` untuk halaman berikutnya; null bila sudah halaman terakhir. */
            'next_cursor' => $page['next_cursor'],
            'has_more' => $page['has_more'],
            /** Waktu server saat permintaan diterima dikurangi 5 menit (ISO 8601 UTC). */
            'server_time' => $serverTime,
        ]]);
    }

    /**
     * Satu anggota menurut NRP
     *
     * Cakupan: `members`. Error: `NOT_FOUND` bila NRP tidak ada.
     */
    public function show(Request $request, string $member_number): BridgingMemberResource
    {
        $member = Member::query()->with(['rank', 'satker', 'workUnit'])->where('member_number', $member_number)->firstOrFail();
        BridgingApi::recordRows($request, 1);

        return new BridgingMemberResource($member);
    }
}
