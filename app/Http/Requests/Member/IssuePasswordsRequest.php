<?php

namespace App\Http\Requests\Member;

use App\Services\MemberService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IssuePasswordsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'member_ids' => ['required', 'array', 'list', 'min:1', 'max:'.MemberService::ISSUE_LIMIT],
            'member_ids.*' => ['required', 'integer', 'distinct', Rule::exists('members', 'id')],
            /** true: terbitkan ulang untuk anggota yang sudah menerima password sementara tetapi belum menggantinya. */
            'reissue' => ['sometimes', 'boolean'],
        ];
    }
}
