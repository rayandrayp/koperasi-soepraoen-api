<?php

namespace App\Http\Requests\Shift;

use Illuminate\Foundation\Http\FormRequest;

class OpenShiftRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Kas awal di laci (rupiah). */
            'opening_cash' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ];
    }
}
