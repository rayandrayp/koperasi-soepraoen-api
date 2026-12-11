<?php

namespace App\Http\Requests\Import;

use Illuminate\Foundation\Http\FormRequest;

class CommitImportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Wajib untuk impor saldo awal: total saldo menurut sistem lama (rupiah). */
            'control_total' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }
}
