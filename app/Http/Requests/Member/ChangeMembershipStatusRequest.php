<?php

namespace App\Http\Requests\Member;

use App\Enums\MembershipStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeMembershipStatusRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'membership_status' => ['required', Rule::enum(MembershipStatus::class)],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ];
    }
}
