<?php

namespace App\Http\Requests\StoreCredit;

use App\Enums\StoreCreditStatus;
use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStoreCreditsRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `active`, `paid_off`, atau `cancelled`. */
            'status' => ['sometimes', Rule::enum(StoreCreditStatus::class)],
            'member_id' => ['sometimes', 'integer'],
            /** `true` = hanya kredit berjalan yang punya angsuran menunggak; `false` = tanpa tunggakan. */
            'overdue' => ['sometimes', 'boolean'],
            /** Cari nomor kredit, nama, atau nomor anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            ...ListQuery::rules(['created_at', 'amount', 'number']),
        ];
    }
}
