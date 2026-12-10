<?php

namespace App\Http\Requests\Import;

use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListImportRowsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Saring baris valid (`true`) atau bermasalah (`false`). */
            'is_valid' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['row_number']),
        ];
    }
}
