<?php

namespace App\Http\Requests\IntegrationClient;

use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;

class ListIntegrationAccessLogsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Hanya log klien ini. */
            'integration_client_id' => ['sometimes', 'integer', 'prohibits:unauthenticated'],
            /** `true` = hanya panggilan tanpa token sah (klien kosong), untuk melihat percobaan akses. */
            'unauthenticated' => ['sometimes', 'boolean'],
            /** Tanggal mulai (Y-m-d, WIB). */
            'from' => ['sometimes', 'date_format:Y-m-d'],
            /** Tanggal sampai (Y-m-d, WIB). */
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
            /** Status HTTP persis, mis. `200` atau `403`. */
            'status' => ['sometimes', 'integer', 'between:100,599'],
            /** Awal path, mis. `/api/bridging/v1/members`. */
            'path' => ['sometimes', 'string', 'max:255'],
            ...ReportExport::rules(),
            ...ListQuery::rules(['created_at']),
        ];
    }
}
