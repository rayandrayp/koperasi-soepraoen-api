<?php

namespace App\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class StoreUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Huruf, angka, titik, garis bawah, atau tanda hubung; tidak dapat diubah. Awalan `SPR-` dicadangkan untuk nomor anggota. */
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'not_regex:/^spr-/i', 'unique:users,username'],
            'name' => ['required', 'string', 'max:100'],
            'role' => ['required', 'in:admin,kasir'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'username.not_regex' => 'Username berawalan SPR- dicadangkan untuk nomor anggota.',
        ];
    }
}
