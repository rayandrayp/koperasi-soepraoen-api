<?php

namespace App\Http\Requests\Report;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;

class StocktakeReportRequest extends ReportRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'stocktake_id' => ['sometimes', 'integer'],
            /** `true` = hanya barang yang selisih, `false` = hanya yang cocok. */
            'has_difference' => ['sometimes', 'boolean'],
        ];
    }
}
