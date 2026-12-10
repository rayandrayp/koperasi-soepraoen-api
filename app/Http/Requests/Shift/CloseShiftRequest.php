<?php

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

class CloseShiftRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Hasil hitung uang fisik di laci (rupiah). */
            'counted_cash' => ['required', 'integer', 'min:0', 'max:10000000000'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
