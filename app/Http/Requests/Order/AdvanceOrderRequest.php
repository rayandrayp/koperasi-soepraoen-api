<?php

namespace App\Http\Requests\Order;

use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdvanceOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** `preparing` (dari `paid`) atau `ready_for_pickup` (dari `paid`/`preparing`). */
            'status' => ['required', Rule::in([OrderStatus::Preparing->value, OrderStatus::ReadyForPickup->value])],
        ];
    }
}
