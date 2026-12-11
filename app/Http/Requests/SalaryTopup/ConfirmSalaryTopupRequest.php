<?php

namespace App\Http\Requests\SalaryTopup;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmSalaryTopupRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Dana yang diterima koperasi dari instansi untuk batch ini (rupiah). Harus ≥ `total_credit`. */
            'funds_received' => ['required', 'integer', 'min:0', 'max:100000000000'],
        ];
    }
}
