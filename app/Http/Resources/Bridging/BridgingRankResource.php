<?php

namespace App\Http\Resources\Bridging;

use App\Models\Rank;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Rank
 */
class BridgingRankResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nama pangkat seperti di USIPA. */
            'name' => $this->name,
            /** Urutan tampil (dari pangkat terendah). */
            'sort_order' => $this->sort_order,
            /** Pangkat nonaktif tidak dipakai untuk anggota baru, tetapi bisa masih dipakai anggota lama. */
            'is_active' => $this->is_active,
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
