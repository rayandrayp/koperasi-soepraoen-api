<?php

namespace App\Http\Resources;

use App\Models\Rank;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Rank
 */
class RankResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'sort_order' => $this->sort_order,
            /** Nominal potongan per pangkat di USIPA (rupiah); null bila tidak ada. */
            'deduction_amount' => $this->deduction_amount,
            'is_active' => $this->is_active,
        ];
    }
}
