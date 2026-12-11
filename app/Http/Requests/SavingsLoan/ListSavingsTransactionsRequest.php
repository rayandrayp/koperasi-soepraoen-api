<?php

namespace App\Http\Requests\SavingsLoan;

use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsTransactionsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['sometimes', Rule::enum(SavingKind::class)],
            'type' => ['sometimes', Rule::enum(SavingsTransactionType::class)],
            ...ListQuery::rules(['created_at']),
        ];
    }
}
