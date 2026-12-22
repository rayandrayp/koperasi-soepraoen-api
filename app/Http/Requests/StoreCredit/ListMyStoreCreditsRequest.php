<?php

namespace App\Http\Requests\StoreCredit;

use App\Enums\StoreCreditStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMyStoreCreditsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `active`, `paid_off`, atau `cancelled`. */
            'status' => ['sometimes', Rule::enum(StoreCreditStatus::class)],
            ...ListQuery::rules(['created_at', 'amount', 'number']),
        ];
    }
}
