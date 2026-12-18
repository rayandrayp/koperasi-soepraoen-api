<?php

namespace App\Validation;

use App\Http\Support\LocalDate;
use Illuminate\Validation\Rule;

/**
 * Aturan data anggota (mengikuti prototype), dipakai form API dan impor CSV.
 */
final class MemberRules
{
    public const NAME = ['string', 'min:3', 'max:100', "regex:/^[\\pL\\s'.,-]+$/u"];

    public const PHONE = ['nullable', 'regex:/^08\d{8,11}$/'];

    public const SALARY_DEDUCTION = ['integer', 'min:0', 'max:2000000', 'multiple_of:1000'];

    public const NUMBER_PATTERN = '/^SPR-\d{4,}$/';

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
    public static function fields(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'name' => [$required, ...self::NAME],
            'work_unit_id' => [$required, 'integer', Rule::exists('work_units', 'id')->where('is_active', true)],
            'phone' => ['sometimes', ...self::PHONE],
            'joined_at' => [$required, ...self::joinedAt()],
            'salary_deduction_amount' => [$required, ...self::SALARY_DEDUCTION],
        ];
    }
}
