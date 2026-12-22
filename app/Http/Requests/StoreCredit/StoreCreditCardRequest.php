<?php

namespace App\Http\Requests\StoreCredit;

use Illuminate\Foundation\Http\FormRequest;

class StoreCreditCardRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `pdf` (A4 siap cetak), `xlsx`, atau `csv`. */
            'format' => ['required', 'string', 'in:csv,xlsx,pdf'],
        ];
    }
}
