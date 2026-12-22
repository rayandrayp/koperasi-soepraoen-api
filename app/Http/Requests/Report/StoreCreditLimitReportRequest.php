<?php

namespace App\Http\Requests\Report;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;

class StoreCreditLimitReportRequest extends StoreCreditReportRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'rank_id' => ['sometimes', 'integer'],
            'satker_id' => ['sometimes', 'integer'],
            /** Hanya anggota yang masih punya kredit berjalan. */
            'with_credit' => ['sometimes', 'boolean'],
        ];
    }
}
