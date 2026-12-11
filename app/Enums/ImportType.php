<?php

namespace App\Enums;

enum ImportType: string
{
    case Products = 'products';
    case Members = 'members';
    case OpeningBalances = 'opening_balances';
}
