<?php

namespace App\Http\Requests\Bridging;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Support\ReportRange;
use App\Services\LoanCalculator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Periode laporan toko di API bridging. Bulan yang sudah lewat `closed`; bulan berjalan `open`.
 */
class StorePeriodRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Bulan laporan (YYYY-MM, WIB); tidak boleh di masa depan. */
            'period' => ['required', 'date_format:Y-m'],
            /** `1` untuk menerima bulan berjalan (angka sementara). */
            'include_open' => ['sometimes', 'boolean'],
        ];
    }

    protected function passedValidation(): void
    {
        if ($this->period() > LoanCalculator::currentPeriod()) {
            throw ValidationException::withMessages(['period' => 'Periode belum berjalan.']);
        }

        if ($this->periodStatus() === 'open' && ! $this->boolean('include_open')) {
            throw new BusinessException(ErrorCode::PeriodNotClosed, "Periode {$this->period()} masih berjalan; angkanya masih berubah. Kirim include_open=1 untuk tetap mengambilnya.", 409);
        }
    }

    public function period(): string
    {
        return $this->string('period')->value();
    }

    public function range(): ReportRange
    {
        return ReportRange::month($this->period());
    }

    /**
     * @return 'open'|'closed'
     */
    public function periodStatus(): string
    {
        return $this->period() < LoanCalculator::currentPeriod() ? 'closed' : 'open';
    }
}
