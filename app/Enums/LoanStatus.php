<?php

namespace App\Enums;

enum LoanStatus: string
{
    case Submitted = 'submitted';
    case Active = 'active';
    case PaidOff = 'paid_off';
    case Rejected = 'rejected';
}
