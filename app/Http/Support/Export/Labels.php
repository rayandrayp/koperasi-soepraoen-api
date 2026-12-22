<?php

namespace App\Http\Support\Export;

use App\Enums\CashShiftStatus;
use App\Enums\DisbursementMethod;
use App\Enums\LoanPaymentType;
use App\Enums\LoanStatus;
use App\Enums\MemberStatus;
use App\Enums\OrderPaymentMethod;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalaryTopupStatus;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\SavingKind;
use App\Enums\SavingsLoanPostingStatus;
use App\Enums\SavingsTransactionType;
use App\Enums\StockMovementType;
use App\Enums\StoreCreditPaymentType;
use App\Enums\StoreCreditStatus;
use App\Enums\WalletTransactionType;
use BackedEnum;

/**
 * Nama tampilan nilai enum untuk Excel/PDF (CSV tetap memakai nilai mentah agar stabil diolah mesin).
 */
final class Labels
{
    /** @var array<class-string, array<string, string>> */
    private const MAP = [
        CashShiftStatus::class => ['open' => 'Dibuka', 'closed' => 'Ditutup'],
        DisbursementMethod::class => ['transfer' => 'Transfer', 'cash' => 'Tunai'],
        LoanPaymentType::class => ['cash_installment' => 'Angsuran tunai', 'early_payoff' => 'Pelunasan dipercepat', 'migration' => 'Migrasi', 'payroll_deduction' => 'Potong gaji'],
        LoanStatus::class => ['submitted' => 'Menunggu persetujuan', 'active' => 'Berjalan', 'paid_off' => 'Lunas', 'rejected' => 'Ditolak'],
        MemberStatus::class => ['active' => 'Aktif', 'inactive' => 'Nonaktif'],
        OrderPaymentMethod::class => ['wallet' => 'Saldo', 'qris' => 'QRIS', 'pay_at_store' => 'Bayar di toko'],
        OrderStatus::class => ['pending_payment' => 'Menunggu pembayaran', 'paid' => 'Dibayar', 'preparing' => 'Disiapkan', 'ready_for_pickup' => 'Siap diambil', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan', 'expired' => 'Kedaluwarsa'],
        PaymentMethod::class => ['cash' => 'Tunai', 'wallet' => 'Saldo', 'qris' => 'QRIS', 'credit' => 'Kredit'],
        SalaryTopupStatus::class => ['draft' => 'Draf', 'confirmed' => 'Dikonfirmasi', 'cancelled' => 'Dibatalkan'],
        SaleSource::class => ['kasir' => 'Kasir', 'online' => 'Online'],
        SaleStatus::class => ['completed' => 'Selesai', 'voided' => 'Void', 'returned' => 'Retur'],
        SavingKind::class => ['pokok' => 'Pokok', 'wajib' => 'Wajib', 'sukarela' => 'Sukarela'],
        SavingsLoanPostingStatus::class => ['draft' => 'Draf', 'reconciled' => 'Direkonsiliasi', 'posted' => 'Diposting', 'cancelled' => 'Dibatalkan'],
        SavingsTransactionType::class => ['opening_balance' => 'Saldo awal', 'deposit' => 'Setoran', 'reversal' => 'Koreksi'],
        StoreCreditPaymentType::class => ['cash_installment' => 'Angsuran tunai', 'payroll_deduction' => 'Potong gaji', 'migration' => 'Migrasi'],
        StoreCreditStatus::class => ['active' => 'Berjalan', 'paid_off' => 'Lunas', 'cancelled' => 'Dibatalkan'],
        StockMovementType::class => ['opening_stock' => 'Stok awal', 'purchase_in' => 'Pembelian', 'purchase_void' => 'Batal pembelian', 'adjustment' => 'Penyesuaian', 'stocktake' => 'Stok opname', 'sale_out' => 'Penjualan', 'sale_return_in' => 'Retur penjualan'],
        WalletTransactionType::class => ['opening_balance' => 'Saldo awal', 'topup_salary' => 'Isi saldo (potong gaji)', 'purchase' => 'Belanja', 'refund' => 'Pengembalian', 'adjustment' => 'Penyesuaian'],
    ];

    public static function of(BackedEnum $value): string
    {
        if (method_exists($value, 'label')) {
            $label = $value->label();
            if (is_string($label)) {
                return $label;
            }
        }

        return self::MAP[$value::class][(string) $value->value] ?? (string) $value->value;
    }

    /**
     * Nama tampilan untuk nilai enum mentah (dari filter query string).
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function value(string $enum, string $value): string
    {
        $case = $enum::tryFrom($value);

        return $case === null ? $value : self::of($case);
    }
}
