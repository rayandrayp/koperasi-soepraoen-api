<?php

namespace App\Http\Resources\Bridging;

use App\Models\Satker;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Satker
 */
class BridgingSatkerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** Nama satuan kerja seperti di USIPA. */
            'name' => $this->name,
            /** Satker nonaktif tidak dipakai untuk anggota baru, tetapi bisa masih dipakai anggota lama. */
            'is_active' => $this->is_active,
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
