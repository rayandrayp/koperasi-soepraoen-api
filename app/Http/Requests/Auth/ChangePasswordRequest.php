<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Validation\PasswordRules;
use Illuminate\Foundation\Http\FormRequest;

class ChangePasswordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->user();

        return [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => PasswordRules::chosen($user->username),
        ];
    }
}
