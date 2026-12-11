<?php

namespace App\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class CompleteOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Kode ambil 4 digit yang ditunjukkan anggota. */
            'pickup_code' => ['required', 'string', 'digits:4'],
        ];
    }
}
