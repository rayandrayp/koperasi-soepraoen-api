<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Support\Export\ReportExport;

/**
 * Mutasi simpanan satu anggota (admin) dengan unduhan CSV/Excel/PDF.
 */
class ExportSavingsTransactionsRequest extends ListSavingsTransactionsRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), ...ReportExport::rules()];
    }
}
