<?php

namespace App\Http\Requests\SavingsLoanPosting;

use App\Enums\SavingsLoanPostingStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsLoanPostingsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode `YYYY-MM`. */
            'period' => ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'status' => ['sometimes', Rule::enum(SavingsLoanPostingStatus::class)],
            ...ListQuery::rules(['created_at', 'period']),
        ];
    }
}
