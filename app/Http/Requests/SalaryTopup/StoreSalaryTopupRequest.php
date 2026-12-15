<?php

namespace App\Http\Requests\SalaryTopup;

use App\Services\SalaryTopupService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreSalaryTopupRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /**
             * Periode `YYYY-MM`, salah satu dari `GET /salary-topups/periods` (2 bulan lalu s.d. bulan depan).
             *
             * @example 2026-12
             */
            'period' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            /** Kosong untuk batch utama. Wajib untuk batch susulan (setelah batch utama periode itu dikonfirmasi), mis. `Susulan Unit Logistik`. */
            'label' => ['nullable', 'string', 'min:3', 'max:100'],
            /** CSV dari bagian keuangan: `periode, no_anggota, nama, unit_kerja, nominal_potong` (koma atau titik koma, UTF-8), maksimal 2 MB dan 5.000 baris. */
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }

    /**
     * Pilihan periode bergeser tiap bulan, jadi diperiksa di sini, bukan dengan `Rule::in`,
     * agar `openapi.json` tidak memuat daftar bulan yang berubah.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->has('period')) {
                return;
            }

            if (! in_array($this->string('period')->value(), SalaryTopupService::selectablePeriods(), true)) {
                $validator->errors()->add('period', trans('validation.in', ['attribute' => $validator->getDisplayableAttribute('period')]));
            }
        }];
    }

    public function label(): ?string
    {
        $label = $this->string('label')->trim()->value();

        return $label === '' ? null : $label;
    }
}
