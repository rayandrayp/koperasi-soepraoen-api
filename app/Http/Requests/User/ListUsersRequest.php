<?php

namespace App\Http\Requests\User;

use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListUsersRequest extends FormRequest
{
    use AcceptsBooleanStrings;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Cari nama (sebagian) atau username (awalan). */
            'q' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', 'in:admin,kasir'],
            'is_active' => ['sometimes', 'boolean'],
            ...ListQuery::rules(['username', 'name', 'created_at', 'last_login_at']),
        ];
    }
}
