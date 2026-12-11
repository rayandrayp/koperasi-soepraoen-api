<?php

namespace App\Http\Requests\SalaryTopup;

use App\Services\SalaryTopupService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSalaryTopupRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Periode `YYYY-MM`: 2 bulan lalu s.d. bulan depan (lihat `GET /salary-topups/periods`). */
            'period' => ['required', 'string', Rule::in(SalaryTopupService::selectablePeriods())],
            /** Kosong untuk batch utama. Wajib untuk batch susulan (setelah batch utama periode itu dikonfirmasi), mis. `Susulan Unit Logistik`. */
            'label' => ['nullable', 'string', 'min:3', 'max:100'],
            /** CSV dari bagian keuangan: `periode, no_anggota, nama, unit_kerja, nominal_potong` (koma atau titik koma, UTF-8), maksimal 2 MB dan 5.000 baris. */
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }

    public function label(): ?string
    {
        $label = $this->string('label')->trim()->value();

        return $label === '' ? null : $label;
    }
}
