<?php

namespace App\Enums;

enum LoanPaymentType: string
{
    case CashInstallment = 'cash_installment';
    case EarlyPayoff = 'early_payoff';
    case Migration = 'migration';
    case PayrollDeduction = 'payroll_deduction';
}
