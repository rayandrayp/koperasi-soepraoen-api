<?php

namespace App\Http\Requests\Stocktake;

use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class StocktakeWorksheetRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Hanya produk dalam kategori ini. */
            'category_id' => ['sometimes', 'integer'],
            ...ReportExport::rules(),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
