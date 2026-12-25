<?php

namespace App\Http\Resources\Bridging;

use App\Models\Member;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Anggota untuk API bridging. Data pribadi yang tidak disimpan RST (email, alamat, tanggal lahir, dst.) tidak ada.
 *
 * @mixin Member
 */
class BridgingMemberResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** ID anggota di RST; tetap walau NRP diubah. */
            'id' => $this->id,
            /** NRP/NIP/No Anggota USIPA. */
            'member_number' => $this->member_number,
            /** ID Pelanggan USIPA; null bila belum diisi koperasi. */
            'usipa_customer_id' => $this->usipa_customer_id,
            'name' => $this->name,
            /** Cocokkan dengan `GET /master/ranks`. */
            'rank_id' => $this->rank_id,
            'rank' => $this->rank?->name,
            /** Cocokkan dengan `GET /master/satkers`. */
            'satker_id' => $this->satker_id,
            'satker' => $this->satker?->name,
            /** Unit kerja internal RST. */
            /** Unit kerja internal RST. Penggantian nama unit tidak mengubah `updated_at`. */
            'work_unit' => $this->workUnit->name,
            /** Status keanggotaan USIPA. */
            'membership_status' => $this->membership_status,
            /** Status akun RST: `active` boleh belanja dan login, `inactive` tidak. */
            'account_status' => $this->status,
            'phone' => $this->phone,
            /** Tanggal masuk (YYYY-MM-DD). */
            'joined_at' => $this->joined_at->toDateString(),
            /** Waktu perubahan terakhir (ISO 8601 UTC). */
            'updated_at' => $this->updated_at->toIso8601ZuluString(),
        ];
    }
}
