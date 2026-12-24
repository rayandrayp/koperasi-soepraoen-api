<?php

namespace App\Enums;

/**
 * Tahap akun login anggota, terpisah dari status anggota (aktif/nonaktif).
 */
enum MemberAccountStatus: string
{
    case NoPassword = 'no_password';
    case Temporary = 'temporary';
    case Activated = 'activated';
}
