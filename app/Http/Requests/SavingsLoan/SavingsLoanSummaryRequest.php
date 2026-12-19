<?php

namespace App\Http\Requests\SavingsLoan;

use App\Http\Support\Export\ReportExport;
use Illuminate\Foundation\Http\FormRequest;

class SavingsLoanSummaryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ReportExport::rules();
    }
}
