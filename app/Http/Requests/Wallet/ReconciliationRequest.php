<?php

namespace App\Http\Requests\Wallet;

use Illuminate\Foundation\Http\FormRequest;

class ReconciliationRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Hari untuk total mutasi per tipe (Y-m-d, zona waktu toko). Default hari ini. */
            'date' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }
}
