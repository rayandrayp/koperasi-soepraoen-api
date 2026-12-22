<?php

namespace App\Validation;

use App\Http\Support\LocalDate;
use App\Models\Member;
use Illuminate\Validation\Rule;

/**
 * Aturan data anggota (mengikuti prototype), dipakai form API dan impor CSV.
 */
final class MemberRules
{
    public const NAME = ['string', 'min:3', 'max:100', "regex:/^[\\pL\\s'.,-]+$/u"];

    public const PHONE = ['nullable', 'regex:/^08\d{8,11}$/'];

    public const SALARY_DEDUCTION = ['integer', 'min:0', 'max:2000000', 'multiple_of:1000'];

    /** Batas kredit belanja (rupiah); null = ikut batas pangkat/bawaan. */
    public const CREDIT_LIMIT = ['nullable', 'integer', 'min:0', 'max:100000000', 'multiple_of:1000'];

    /** NRP/NIP/No Anggota USIPA: 1–18 angka. */
    public const NUMBER_PATTERN = '/^\d{1,18}$/';

    public const USIPA_CUSTOMER_ID = ['nullable', 'string', 'max:30'];

    /**
     * Tanggal bergabung paling lambat hari ini di zona toko (WIB), bukan zona aplikasi (UTC).
     *
     * @return list<string>
     */
    public static function joinedAt(): array
    {
        return ['date_format:Y-m-d', 'before_or_equal:'.LocalDate::today()];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fields(?Member $current = null): array
    {
        $required = $current === null ? 'required' : 'sometimes';

        return [
            /** NRP/NIP/No Anggota USIPA (1–18 angka); sekaligus username login anggota. */
            'member_number' => [$required, 'string', 'regex:'.self::NUMBER_PATTERN, Rule::unique('members', 'member_number')->ignore($current?->id), Rule::unique('users', 'username')->ignore($current?->user_id)],
            'usipa_customer_id' => ['sometimes', ...self::USIPA_CUSTOMER_ID, Rule::unique('members', 'usipa_customer_id')->ignore($current?->id)],
            'name' => [$required, ...self::NAME],
            'rank_id' => ['sometimes', 'nullable', 'integer', Rule::exists('ranks', 'id')->where('is_active', true)],
            'work_unit_id' => [$required, 'integer', Rule::exists('work_units', 'id')->where('is_active', true)],
            'satker_id' => ['sometimes', 'nullable', 'integer', Rule::exists('satkers', 'id')->where('is_active', true)],
            'phone' => ['sometimes', ...self::PHONE],
            'joined_at' => [$required, ...self::joinedAt()],
            'salary_deduction_amount' => [$required, ...self::SALARY_DEDUCTION],
            /** Batas kredit belanja khusus anggota ini; null = ikut batas pangkat, lalu batas bawaan. 0 = tidak boleh kredit. */
            'credit_limit' => ['sometimes', ...self::CREDIT_LIMIT],
        ];
    }
}
