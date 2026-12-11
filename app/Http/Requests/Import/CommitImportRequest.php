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
            /** Wajib untuk impor saldo awal, simpanan awal (total semua jenis), dan pinjaman lama (total sisa pokok): total menurut sistem lama (rupiah). */
            'control_total' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
        ];
    }
}
