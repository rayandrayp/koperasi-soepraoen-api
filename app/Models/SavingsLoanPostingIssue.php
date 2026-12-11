<?php

namespace App\Models;

use App\Enums\DeductionIssue;
use Illuminate\Database\Eloquent\Model;

/**
 * Baris berkas realisasi yang tidak cocok dengan daftar potongan; dananya perlu diklarifikasi.
 *
 * @property int $id
 * @property int $savings_loan_posting_id
 * @property int $row_number
 * @property string $member_number
 * @property string|null $name
 * @property string $raw_amount
 * @property int|null $amount
 * @property DeductionIssue $issue
 * @property string|null $note
 */
class SavingsLoanPostingIssue extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'issue' => DeductionIssue::class,
        ];
    }
}
