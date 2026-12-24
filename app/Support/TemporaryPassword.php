<?php

namespace App\Support;

/**
 * Password sementara yang dibaca dari kertas: tanpa huruf besar dan tanpa karakter yang mirip (0/o, 1/l/i).
 */
final class TemporaryPassword
{
    private const CHARACTERS = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const LENGTH = 10;

    public static function generate(): string
    {
        return implode('', array_map(
            fn () => self::CHARACTERS[random_int(0, strlen(self::CHARACTERS) - 1)],
            range(1, self::LENGTH),
        ));
    }
}
