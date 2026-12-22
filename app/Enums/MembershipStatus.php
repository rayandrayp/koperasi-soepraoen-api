<?php

namespace App\Enums;

/**
 * Status keanggotaan mengikuti USIPA. Terpisah dari `MemberStatus` (boleh tidaknya akun dipakai).
 */
enum MembershipStatus: string
{
    case Active = 'active';
    case Mutation = 'mutation';
    case Retired = 'retired';
    case Deceased = 'deceased';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Aktif',
            self::Mutation => 'Mutasi',
            self::Retired => 'Pensiun',
            self::Deceased => 'Meninggal Dunia',
        };
    }
}
