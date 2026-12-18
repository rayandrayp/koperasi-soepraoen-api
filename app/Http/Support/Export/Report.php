<?php

namespace App\Http\Support\Export;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Http\Support\CsvExport;
use App\Http\Support\ReportRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laporan siap unduh dalam CSV, Excel, atau PDF dari satu definisi.
 *
 * - CSV: tabel pertama saja, judul kolom snake_case dan nilai mentah (stabil untuk diolah mesin).
 * - Excel: kop koperasi, judul, periode, filter, ringkasan, header berwarna yang dibekukan, filter kolom,
 *   format Rupiah/tanggal, baris total dengan rumus SUM, siap cetak A4. Satu sheet per tabel.
 * - PDF: kop, ringkasan, tabel dengan header berulang di tiap halaman, baris total, nomor halaman, dan kolom tanda tangan.
 */
final class Report
{
    public ?string $period = null;

    /** @var array<string, string> */
    public array $filters = [];

    /** @var list<array{label: string, value: mixed, type: ColumnType}> */
    public array $summary = [];

    /** @var list<Table> */
    public array $tables = [];

    public bool $landscape = true;

    /** @var list<string> */
    public array $notes = [];

    public ?string $printedBy = null;

    private ?string $periodSlug = null;

    private function __construct(
        public readonly string $title,
        private readonly string $csvFilename,
    ) {}

    /**
     * @param  string  $csvFilename  nama berkas CSV (dipertahankan dari versi sebelumnya), mis. `stok-2026-12-18.csv`
     */
    public static function make(string $title, string $csvFilename): self
    {
        return new self($title, $csvFilename);
    }

    public function range(ReportRange $range): self
    {
        return $this->dates($range->from, $range->to);
    }

    public function dates(?string $from, ?string $to): self
    {
        if ($from === null && $to === null) {
            return $this;
        }

        if ($from !== null && $to !== null) {
            $this->period = Formatter::range($from, $to);
            $this->periodSlug = $from === $to ? $from : "{$from} sd {$to}";
        } elseif ($from !== null) {
            $this->period = 'Sejak '.Formatter::longDate($from);
            $this->periodSlug = "sejak {$from}";
        } else {
            $this->period = 'Sampai '.Formatter::longDate((string) $to);
            $this->periodSlug = "sd {$to}";
        }

        return $this;
    }

    /** Teks periode bebas, mis. `Posisi 18 Desember 2026 pukul 14:05 WIB`. */
    public function periodText(string $text, ?string $slug = null): self
    {
        $this->period = $text;
        $this->periodSlug = $slug;

        return $this;
    }

    public function filter(string $label, ?string $value): self
    {
        if ($value !== null && trim($value) !== '') {
            $this->filters[$label] = $value;
        }

        return $this;
    }

    public function summary(string $label, mixed $value, ColumnType $type = ColumnType::Money): self
    {
        $this->summary[] = ['label' => $label, 'value' => $value, 'type' => $type];

        return $this;
    }

    /**
     * @param  list<Column>  $columns
     * @param  iterable<mixed>|\Illuminate\Database\Eloquent\Builder<*>|\Illuminate\Database\Query\Builder  $rows
     */
    public function table(string $title, array $columns, iterable|Builder|\Illuminate\Database\Query\Builder $rows, ?string $emptyText = null): self
    {
        $this->tables[] = new Table($title, $columns, $rows, $emptyText ?? 'Tidak ada data pada periode/filter ini.');

        return $this;
    }

    public function portrait(): self
    {
        $this->landscape = false;

        return $this;
    }

    public function note(string $note): self
    {
        $this->notes[] = $note;

        return $this;
    }

    public function documentFilename(ExportFormat $format): string
    {
        $name = $this->title.' '.($this->periodSlug ?? Formatter::now()->format('Y-m-d'));

        return trim((string) preg_replace('/[^\pL\pN ._-]+/u', ' ', $name)).'.'.$format->extension();
    }

    public function download(Request $request, ExportFormat $format): Response
    {
        $this->printedBy ??= $request->user()?->getAttribute('name');
        $this->guardRowLimits($format);

        return match ($format) {
            ExportFormat::Csv => $this->csv(),
            ExportFormat::Xlsx => (new XlsxWriter)->download($this),
            ExportFormat::Pdf => (new PdfWriter)->download($this),
            ExportFormat::Json => throw new \LogicException('JSON bukan format unduhan.'),
        };
    }

    private function csv(): Response
    {
        $table = $this->tables[0];
        $columns = $table->csvColumns();

        return CsvExport::download(
            $this->csvFilename,
            array_map(fn (Column $c) => (string) $c->csv, $columns),
            (function () use ($table, $columns) {
                foreach ($table->items() as $item) {
                    yield array_map(fn (Column $c) => ($c->value)($item), $columns);
                }
            })(),
        );
    }

    private function guardRowLimits(ExportFormat $format): void
    {
        $max = $format === ExportFormat::Pdf ? ReportExport::maxPdfRows() : ReportExport::maxRows();
        $tables = $format === ExportFormat::Csv ? [$this->tables[0]] : $this->tables;
        $total = 0;

        foreach ($tables as $table) {
            $total += $table->count() ?? 0;
        }

        if ($total > $max) {
            $hint = $format === ExportFormat::Pdf ? ' Gunakan Excel untuk data sebanyak ini, atau persempit filter.' : ' Persempit filter (mis. rentang tanggal).';

            throw new BusinessException(ErrorCode::ValidationFailed, 'Hasil ekspor melebihi '.number_format($max, 0, ',', '.').' baris.'.$hint, 422);
        }
    }
}
