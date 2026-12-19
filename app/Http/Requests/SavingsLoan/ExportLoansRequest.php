<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Support\Export\ReportExport;

/**
 * Daftar pinjaman (admin) dengan unduhan CSV/Excel/PDF.
 */
class ExportLoansRequest extends ListLoansRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), ...ReportExport::rules()];
    }
}
