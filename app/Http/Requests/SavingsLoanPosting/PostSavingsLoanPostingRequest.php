<?php

namespace App\Http\Requests\SavingsLoanPosting;

use App\Http\Requests\Concerns\RequiresIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

class PostSavingsLoanPostingRequest extends FormRequest
{
    use RequiresIdempotencyKey;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Total terpotong di berkas realisasi menurut bagian keuangan (rupiah). Harus sama dengan `realization.total_deducted`. */
            'control_total' => ['required', 'integer', 'min:0', 'max:100000000000'],
        ];
    }
}
