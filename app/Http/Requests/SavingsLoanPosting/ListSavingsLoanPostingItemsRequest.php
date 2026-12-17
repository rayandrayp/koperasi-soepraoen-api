<?php

namespace App\Http\Requests\SavingsLoanPosting;

use App\Enums\DeductionResult;
use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListSavingsLoanPostingItemsRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Hasil rekonsiliasi: `full`, `partial`, `failed`, `missing`, `mismatch`. */
            'status' => ['sometimes', Rule::enum(DeductionResult::class)],
            /** `true` = hanya anggota yang punya angsuran di periode ini. */
            'has_installments' => ['sometimes', 'boolean'],
            /** Cari nama atau nomor anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            ...ListQuery::rules(['member_number', 'total_amount']),
        ];
    }
}
