<?php

namespace App\Http\Requests\SavingsLoan;

use App\Enums\LoanStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListLoansRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Satu atau beberapa status dipisah koma, mis. `active,paid_off`. */
            'status' => ['sometimes', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (explode(',', (string) $value) as $status) {
                    if (LoanStatus::tryFrom(trim($status)) === null) {
                        $fail('Status pinjaman tidak dikenal.');
                    }
                }
            }],
            /** `true` = hanya pinjaman berjalan yang punya angsuran menunggak (belum dibayar, periodenya sudah lewat atau sudah diposting). */
            'overdue' => ['sometimes', 'boolean'],
            'member_id' => ['sometimes', 'integer'],
            /** Cari nomor pinjaman, nama, atau nomor anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            ...ListQuery::rules(['submitted_at', 'amount', 'number']),
        ];
    }

    /**
     * @return list<string>
     */
    public function statuses(): array
    {
        return $this->filled('status') ? array_map('trim', explode(',', $this->string('status')->value())) : [];
    }
}
