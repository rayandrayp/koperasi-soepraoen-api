<?php

namespace App\Http\Requests\Member;

use App\Models\Member;
use App\Validation\MemberRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Status akun diubah lewat activate/deactivate dan status keanggotaan lewat membership-status, bukan di sini.
 */
class UpdateMemberRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Member $member */
        $member = $this->route('member');

        return MemberRules::fields($member);
    }
}
