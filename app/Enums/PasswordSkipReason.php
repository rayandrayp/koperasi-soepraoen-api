<?php

namespace App\Enums;

/**
 * Alasan anggota dilewati pada penerbitan password massal.
 */
enum PasswordSkipReason: string
{
    case AccountInactive = 'account_inactive';
    case AlreadyActivated = 'already_activated';
    case AlreadyIssued = 'already_issued';
}
