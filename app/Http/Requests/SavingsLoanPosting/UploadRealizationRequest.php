<?php

namespace App\Http\Requests\SavingsLoanPosting;

use Illuminate\Foundation\Http\FormRequest;

class UploadRealizationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** CSV realisasi dari bagian keuangan: wajib `periode, no_anggota, terpotong`; opsional `nama, total_potong, keterangan` (koma atau titik koma, UTF-8). `terpotong` = nominal yang benar-benar terpotong (0 bila tidak terpotong). Maksimal 2 MB dan 5.000 baris. */
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }
}
