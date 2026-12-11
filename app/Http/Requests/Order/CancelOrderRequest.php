<?php

namespace App\Http\Requests\Order;

use App\Enums\Role;
use Illuminate\Foundation\Http\FormRequest;

class CancelOrderRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $staff = $this->user()?->hasRole(Role::Admin->value) === true;

        return [
            /** Alasan pembatalan; wajib untuk admin. */
            'reason' => [$staff ? 'required' : 'nullable', 'string', 'min:5', 'max:255'],
        ];
    }
}
