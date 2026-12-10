<?php

namespace App\Http\Requests\Stock;

use App\Enums\StockAdjustmentReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockAdjustmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Positif menambah, negatif mengurangi stok. Tidak boleh 0. */
            'quantity' => ['required', 'integer', 'not_in:0', 'min:-1000000', 'max:1000000'],
            'reason' => ['required', Rule::enum(StockAdjustmentReason::class)],
            'note' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
