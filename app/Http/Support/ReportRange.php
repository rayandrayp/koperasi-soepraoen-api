<?php

namespace App\Http\Support;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * Rentang laporan dalam hari zona toko: today, 7d, 30d, month (bulan berjalan), atau custom (from–to, maks 366 hari).
 */
final class ReportRange
{
    public const MAX_DAYS = 366;

    private function __construct(
        public readonly string $from,
        public readonly string $to,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            /** `today`, `7d` (7 hari terakhir termasuk hari ini), `30d`, `month` (bulan berjalan), atau `custom` dengan `from`/`to`. Default `today`. */
            'range' => ['sometimes', 'string', 'in:today,7d,30d,month,custom'],
            /** Tanggal mulai (Y-m-d, zona waktu toko); wajib untuk `custom`. */
            'from' => ['required_if:range,custom', 'date_format:Y-m-d'],
            /** Tanggal akhir (Y-m-d, zona waktu toko); wajib untuk `custom`, maksimal 366 hari dari `from`. */
            'to' => ['required_if:range,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    public static function fromRequest(FormRequest $request): self
    {
        $today = CarbonImmutable::now((string) config('koperasi.timezone'))->startOfDay();

        return match ($request->string('range', 'today')->value()) {
            '7d' => new self($today->subDays(6)->toDateString(), $today->toDateString()),
            '30d' => new self($today->subDays(29)->toDateString(), $today->toDateString()),
            'month' => new self($today->startOfMonth()->toDateString(), $today->toDateString()),
            'custom' => new self($request->string('from')->value(), $request->string('to')->value()),
            default => new self($today->toDateString(), $today->toDateString()),
        };
    }

    /** Satu bulan kalender (`YYYY-MM`) dalam zona toko. */
    public static function month(string $period): self
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $period, (string) config('koperasi.timezone'));
        if (! $start instanceof CarbonImmutable) {
            throw new \InvalidArgumentException("Periode tidak valid: {$period}");
        }

        return new self($start->toDateString(), $start->endOfMonth()->toDateString());
    }

    public static function lastDays(int $days): self
    {
        $today = CarbonImmutable::now((string) config('koperasi.timezone'))->startOfDay();

        return new self($today->subDays($days - 1)->toDateString(), $today->toDateString());
    }

    public function startUtc(): Carbon
    {
        return LocalDate::startOfDayUtc($this->from);
    }

    public function endUtc(): Carbon
    {
        return LocalDate::endOfDayUtc($this->to);
    }

    /**
     * @return list<string>
     */
    public function dates(): array
    {
        $dates = [];
        for ($day = CarbonImmutable::parse($this->from); $day->toDateString() <= $this->to; $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return $dates;
    }

    /**
     * Selisih zona toko terhadap UTC dalam menit, untuk mengelompokkan kolom UTC per tanggal toko
     * (`DATE(DATE_ADD(kolom, INTERVAL ? MINUTE))`). Zona toko (WIB) tanpa DST, sehingga offset tetap.
     */
    public static function offsetMinutes(): int
    {
        return CarbonImmutable::now((string) config('koperasi.timezone'))->utcOffset();
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }
}
