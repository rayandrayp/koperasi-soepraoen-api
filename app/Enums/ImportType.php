<?php

namespace App\Enums;

enum ImportType: string
{
    case Products = 'products';
    case Members = 'members';
    case OpeningBalances = 'opening_balances';
    case OpeningSavings = 'opening_savings';
    case OpeningLoans = 'opening_loans';
    case OpeningStoreCredits = 'opening_store_credits';
}
