<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jadwal angsuran. `paid_at` diisi bersama baris loan_payments yang melunasinya.
 *
 * @property int $id
 * @property int $loan_id
 * @property int $number
 * @property string $period
 * @property int $principal
 * @property int $interest
 * @property Carbon|null $paid_at
 * @property int|null $loan_payment_id
 * @property string|null $deduction_failure alasan gagal potong gaji (angsuran menjadi tunggakan)
 * @property-read Loan $loan
 * @property-read LoanPayment|null $payment
 */
class LoanInstallment extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'principal' => 'integer',
            'interest' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function total(): int
    {
        return $this->principal + $this->interest;
    }

    /**
     * @return BelongsTo<Loan, $this>
     */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /**
     * @return BelongsTo<LoanPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(LoanPayment::class, 'loan_payment_id');
    }
}
