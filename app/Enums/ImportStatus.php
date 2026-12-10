<?php

namespace App\Enums;

enum ImportStatus: string
{
    case Draft = 'draft';
    case Committed = 'committed';
    case Cancelled = 'cancelled';
}
