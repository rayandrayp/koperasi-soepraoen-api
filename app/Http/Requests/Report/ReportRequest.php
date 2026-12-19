<?php

namespace App\Http\Requests\Report;

use App\Http\Support\Export\ReportExport;
use App\Http\Support\ListQuery;
use App\Http\Support\ReportRange;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Laporan dengan rentang tanggal (zona toko), paginasi, dan ekspor CSV.
 */
class ReportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...ReportRange::rules(),
            ...ReportExport::rules(),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.ListQuery::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->filled(['from', 'to'])) {
                return;
            }

            $days = CarbonImmutable::parse($this->string('from')->value())->diffInDays(CarbonImmutable::parse($this->string('to')->value())) + 1;
            if ($days > ReportRange::MAX_DAYS) {
                $validator->errors()->add('to', 'Rentang laporan maksimal '.ReportRange::MAX_DAYS.' hari.');
            }
        }];
    }

    public function range(): ReportRange
    {
        return ReportRange::fromRequest($this);
    }
}
