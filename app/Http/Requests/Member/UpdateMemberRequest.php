<?php

namespace App\Http\Requests\Member;

use App\Validation\MemberRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Status diubah lewat endpoint activate/deactivate, bukan di sini.
 */
class UpdateMemberRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return MemberRules::fields(partial: true);
    }
}
