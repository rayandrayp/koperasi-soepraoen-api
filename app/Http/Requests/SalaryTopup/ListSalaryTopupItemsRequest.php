<?php

namespace App\Http\Requests\SalaryTopup;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListSalaryTopupItemsRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `true` hanya baris valid, `false` hanya baris bermasalah. */
            'is_valid' => ['sometimes', 'boolean'],
            /** `true` hanya baris yang punya peringatan. */
            'has_warnings' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['row_number', 'amount']),
        ];
    }
}
