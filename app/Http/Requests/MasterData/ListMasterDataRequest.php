<?php

namespace App\Http\Requests\MasterData;

use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListMasterDataRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari berdasarkan nama (sebagian). */
            'q' => ['sometimes', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['name', 'created_at']),
        ];
    }
}
