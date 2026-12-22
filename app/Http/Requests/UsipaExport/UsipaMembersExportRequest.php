<?php

namespace App\Http\Requests\UsipaExport;

use Illuminate\Foundation\Http\FormRequest;

class UsipaMembersExportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /**
             * Anggota yang dibuat sejak tanggal ini (`YYYY-MM-DD`, WIB). Kosong = sejak unduhan berkas anggota terakhir;
             * bila belum pernah diunduh, semua anggota.
             */
            'since' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** Hanya `csv`: Import Anggota USIPA menerima `.xls`/`.csv`, bukan `.xlsx`. */
            'format' => ['sometimes', 'string', 'in:csv'],
        ];
    }
}
