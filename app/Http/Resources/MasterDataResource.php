<?php

namespace App\Http\Resources;

use App\Models\Category;
use App\Models\Satker;
use App\Models\WorkUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Unit kerja, satker, atau kategori.
 *
 * @property WorkUnit|Satker|Category $resource
 */
class MasterDataResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, is_active: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            /** @var int */
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            /** @var bool */
            'is_active' => $this->resource->is_active,
        ];
    }
}
