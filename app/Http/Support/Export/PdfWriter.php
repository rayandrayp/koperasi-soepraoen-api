<?php

namespace App\Http\Support\Export;

use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;

/**
 * PDF A4 bergaya PUSKOPAD: kop (logo, nama, kontak, garis hitam), judul huruf besar, baris info, ringkasan, tabel
 * bergaris hitam dengan header berulang di setiap halaman, "TOTAL KESELURUHAN", catatan, tanda tangan di kanan
 * bawah, serta "Halaman x dari y" di kaki halaman.
 */
final class PdfWriter
{
    public function download(Report $report): Response
    {
        return new Response($this->render($report), 200, [
            'Content-Type' => ExportFormat::Pdf->contentType(),
            'Content-Disposition' => 'attachment; filename="'.$report->documentFilename(ExportFormat::Pdf).'"',
        ]);
    }

    public function render(Report $report): string
    {
        // 1.000 baris ≈ 35 halaman ≈ 250 MB dan beberapa detik di dompdf; beri ruang bila batas server lebih kecil.
        if ($this->bytes((string) ini_get('memory_limit')) < 512 * 1024 * 1024 && ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '512M');
        }
        @set_time_limit(120);

        $fontCache = storage_path('framework/cache/dompdf');
        if (! is_dir($fontCache)) {
            @mkdir($fontCache, 0775, true);
        }

        $options = new Options;
        $options->setDefaultFont('DejaVu Sans');
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setFontCache($fontCache);
        $options->setTempDir(sys_get_temp_dir());
        $options->setChroot([base_path()]);
        $options->setDpi(96);

        $pdf = new Dompdf($options);
        $pdf->setPaper('A4', $report->landscape ? 'landscape' : 'portrait');
        $pdf->loadHtml($this->html($report), 'UTF-8');
        $pdf->addInfo('Title', $report->title);
        $pdf->addInfo('Author', ReportExport::letterhead()['cooperative']);
        $pdf->render();

        $canvas = $pdf->getCanvas();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans') ?? 'Helvetica';
        $width = $canvas->get_width();
        $height = $canvas->get_height();
        $footer = ReportExport::letterhead()['cooperative'].' — '.$report->title;
        $canvas->page_text(34, $height - 26, $footer, $font, 7, [0.3, 0.3, 0.3]);
        $canvas->page_text($width - 116, $height - 26, 'Halaman {PAGE_NUM} dari {PAGE_COUNT}', $font, 7, [0.3, 0.3, 0.3]);

        return (string) $pdf->output();
    }

    /** HTML yang dirender dompdf; terpisah agar isi laporan bisa diuji tanpa membongkar PDF. */
    public function html(Report $report): string
    {
        return view('exports.report', $this->viewData($report))->render();
    }

    private function bytes(string $value): int
    {
        $number = (int) $value;

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Report $report): array
    {
        $tables = [];

        foreach ($report->tables as $table) {
            $columns = $table->documentColumns(ExportFormat::Pdf);
            $rows = [];
            $totals = array_fill(0, count($columns), 0);

            // Lebar alami tiap kolom (karakter): isi terpanjang, minimal kata terpanjang di judulnya.
            $natural = array_map(fn (Column $c) => max(array_map('mb_strlen', explode(' ', $c->label))), $columns);

            foreach ($table->items() as $item) {
                $cells = [];
                foreach ($columns as $i => $column) {
                    $raw = ($column->value)($item);
                    $typed = Formatter::typed($raw, $column->type);
                    // Nol di kolom rupiah ditulis "–" agar angka yang berarti mudah terlihat.
                    $text = $column->type === ColumnType::Money && $typed === 0 ? '–' : Formatter::display($raw, $column->type);
                    $cells[] = $text;
                    $natural[$i] = max($natural[$i], mb_strlen($text));
                    if ($column->total && is_numeric($typed)) {
                        $totals[$i] += $typed;
                    }
                }
                $rows[] = $cells;
            }

            foreach ($columns as $i => $column) {
                if ($column->total && $rows !== []) {
                    $natural[$i] = max($natural[$i], mb_strlen(Formatter::display((int) round($totals[$i]), $column->type)));
                }
            }

            // Teks bebas dibatasi agar tidak memakan tempat kolom angka; teks panjang dibungkus.
            $weights = array_map(fn (Column $c, int $n) => match (true) {
                $c->wrap => min(max($n, 12), 36),
                $c->type === ColumnType::Text => min(max($n, 6), 26),
                $c->type === ColumnType::Code => min($n, 20),
                default => $n,
            } + 2.5, $columns, $natural);
            $sum = array_sum($weights) ?: 1;
            $hasWrap = array_filter($columns, fn (Column $c) => $c->wrap) !== [];
            // Tabel dipecah per halaman: dompdf melambat tajam pada satu tabel panjang. Ukuran potongan dibuat
            // longgar agar satu potongan muat satu halaman; header kolom diulang di setiap halaman.
            $perPage = (int) floor(($report->landscape ? 24 : 38) * ($hasWrap ? 0.6 : 1));
            $firstPage = max(6, $perPage - ($report->summary !== [] ? 12 : 6) - (count($tables) * 8));

            $tables[] = [
                'title' => $table->title,
                'widths' => array_map(fn (float $w) => round($w / $sum * 96, 2), $weights),
                'chunks' => $rows === [] ? [[]] : array_merge(
                    [array_slice($rows, 0, $firstPage, true)],
                    array_chunk(array_slice($rows, $firstPage, null, true), $perPage, true),
                ),
                'emptyText' => $table->emptyText,
                'columns' => array_map(fn (Column $c) => [
                    'label' => $c->label,
                    'align' => match (true) {
                        $c->type->isNumeric() => 'num',
                        in_array($c->type, [ColumnType::Date, ColumnType::DateTime, ColumnType::Period, ColumnType::Boolean], true) => 'mid',
                        default => $c->wrap ? 'wrap' : 'txt',
                    },
                    'nowrap' => ! $c->wrap && ! in_array($c->type, [ColumnType::Text, ColumnType::Code], true),
                ], $columns),
                'groups' => Table::headerGroups($columns),
                'rows' => $rows,
                'totals' => $table->hasTotals() && $rows !== [] ? array_map(
                    fn (Column $c, int|float $sum) => $c->total ? Formatter::display((int) round($sum), $c->type === ColumnType::BasisPoints ? ColumnType::Integer : $c->type) : null,
                    $columns,
                    $totals,
                ) : null,
            ];
        }

        return [
            'report' => $report,
            'title' => mb_strtoupper($report->title),
            'head' => ReportExport::letterhead(),
            'contact' => ReportExport::contactLine(),
            'logo' => ReportExport::logoDataUri(),
            'sign' => $report->signature(),
            'tables' => $tables,
            'summary' => array_map(fn (array $s) => ['label' => $s['label'], 'value' => Formatter::display($s['value'], $s['type'])], $report->summary),
            'printedAt' => Formatter::now()->format('d/m/Y H:i').' WIB',
            'landscape' => $report->landscape,
            'compact' => max(array_map(fn (array $t) => count($t['columns']), $tables) ?: [0]) > 12,
        ];
    }
}
