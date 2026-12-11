<?php

namespace App\Enums;

enum SalaryTopupStatus: string
{
    case Draft = 'draft';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';
}
