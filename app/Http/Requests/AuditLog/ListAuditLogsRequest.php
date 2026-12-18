<?php

namespace App\Http\Requests\AuditLog;

use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListAuditLogsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Jenis aksi persis (mis. `wallet.adjusted`), atau awalan yang diakhiri titik (mis. `wallet.`). Daftar aksi: `GET /audit-logs/actions`. */
            'action' => ['sometimes', 'string', 'max:100'],
            /** Pengguna yang melakukan aksi. */
            'user_id' => ['sometimes', 'integer'],
            /** Jenis objek dalam nama pendek, mis. `member`, `product`, `sale`, `user`. */
            'auditable_type' => ['sometimes', 'string', 'max:50', 'regex:/^[a-z_]+$/'],
            /** Id objek; dipakai bersama `auditable_type`. */
            'auditable_id' => ['required_with:auditable_type', 'integer'],
            /** Tanggal mulai (Y-m-d, zona waktu toko). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal sampai (Y-m-d, zona waktu toko). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['created_at']),
        ];
    }
}
