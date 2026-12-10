<?php

namespace App\Http\Requests\Member;

use App\Validation\MemberRules;
use Illuminate\Foundation\Http\FormRequest;

class StoreMemberRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return MemberRules::fields();
    }
}
