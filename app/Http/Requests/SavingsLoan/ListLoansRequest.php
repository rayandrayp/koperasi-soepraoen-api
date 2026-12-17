<?php

namespace App\Http\Requests\SavingsLoan;

use App\Enums\LoanStatus;
use App\Http\Requests\Concerns\AcceptsBooleanStrings;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListLoansRequest extends FormRequest
{
    use AcceptsBooleanStrings;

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
            /** Hanya pinjaman yang disetujui/ditolak sejak tanggal ini (Y-m-d, zona waktu toko). */
            'decided_from' => ['sometimes', 'date_format:Y-m-d'],
            /** Cari nomor pinjaman, nama, atau nomor anggota. */
            'q' => ['sometimes', 'string', 'max:100'],
            /** `overdue_amount` = total angsuran menunggak (lihat filter `overdue`); `-overdue_amount` untuk tunggakan terbanyak dulu. */
            ...ListQuery::rules(['submitted_at', 'decided_at', 'amount', 'number', 'overdue_amount']),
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
