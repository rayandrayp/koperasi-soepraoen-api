<?php

namespace App\Http\Resources;

use App\Models\Category;
use App\Models\WorkUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Unit kerja atau kategori.
 *
 * @property WorkUnit|Category $resource
 */
class MasterDataResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, is_active: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'is_active' => $this->resource->is_active,
        ];
    }
}
