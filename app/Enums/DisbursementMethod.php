<?php

namespace App\Enums;

enum DisbursementMethod: string
{
    case Transfer = 'transfer';
    case Cash = 'cash';
}
