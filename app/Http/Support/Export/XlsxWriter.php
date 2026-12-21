<?php

namespace App\Http\Support\Export;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\Common\Entity\Sheet;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\HeaderFooter;
use OpenSpout\Writer\XLSX\Options\PageMargin;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Properties;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Excel bergaya PUSKOPAD. Setiap sheet (satu per tabel):
 * baris 1–3 digabung selebar tabel (nama koperasi, judul, info periode/filter/tanggal unduh), ringkasan (sheet pertama),
 * kepala tabel abu bergaris hitam, kolom No, data, "TOTAL KESELURUHAN" (SUBTOTAL, ikut menyesuaikan saat difilter),
 * catatan (sheet pertama), dan tanda tangan di kanan bawah. Header dibekukan dan filter kolom tetap ada (tidak tercetak).
 * Cetak A4 muat selebar halaman dengan header berulang dan nomor halaman. openspout tidak bisa menyisipkan gambar,
 * jadi logo hanya ada di PDF.
 */
final class XlsxWriter
{
    private const BLACK = '000000';

    private const GREY = 'F0F0F0';

    private const NO_WIDTH = 5.0;

    private Options $options;

    /** @var array<string, Style> */
    private array $styles = [];

    /** @var int<0, max> */
    private int $sheetIndex = 0;

    /**
     * Baris terakhir yang ditulis (1-based) pada sheet aktif; 0 = belum ada.
     *
     * @var int<0, max>
     */
    private int $row = 0;

    public function download(Report $report): BinaryFileResponse
    {
        $path = $this->write($report);

        return response()->download($path, $report->documentFilename(ExportFormat::Xlsx), [
            'Content-Type' => ExportFormat::Xlsx->contentType(),
        ])->deleteFileAfterSend();
    }

    public function write(Report $report): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lap').'.xlsx';
        $head = ReportExport::letterhead();

        $this->options = new Options;
        $this->options->setPageSetup(new PageSetup(
            $report->landscape ? PageOrientation::LANDSCAPE : PageOrientation::PORTRAIT,
            PaperSize::A4,
            fitToHeight: 0,
            fitToWidth: 1,
        ));
        $this->options->setPageMargin(new PageMargin(0.6, 0.4, 0.7, 0.4, 0.3, 0.3));
        $this->options->setHeaderFooter(new HeaderFooter(
            // openspout menulis teks kaki halaman apa adanya ke XML, jadi di-escape di sini.
            oddFooter: htmlspecialchars('&L&8'.$this->escapeHeader($head['cooperative'].' — '.$report->title).'&R&8Halaman &P dari &N', ENT_XML1),
        ));
        $this->options->setProperties(new Properties(
            title: $report->title,
            subject: $report->period,
            application: $head['cooperative'],
            creator: $report->printedBy ?? $head['cooperative'],
            lastModifiedBy: $report->printedBy ?? $head['cooperative'],
            language: 'id-ID',
        ));

        $writer = new Writer($this->options);
        $writer->openToFile($path);

        foreach ($report->tables as $index => $table) {
            if ($index > 0) {
                $writer->addNewSheetAndMakeItCurrent();
                $this->sheetIndex++;
            }
            $this->tableSheet($writer->getCurrentSheet(), $writer, $report, $table, first: $index === 0);
        }

        $writer->close();

        return $path;
    }

    private function tableSheet(Sheet $sheet, Writer $writer, Report $report, Table $table, bool $first): void
    {
        $columns = $table->documentColumns();
        $last = count($columns);
        // Lebar setiap kolom sheet, termasuk kolom No di depan.
        $widths = [self::NO_WIDTH, ...array_map(fn (Column $c) => $c->widthOrDefault(), $columns)];
        $this->row = 0;

        $sheet->setName($this->sheetName($table->title));
        foreach ($widths as $i => $width) {
            $sheet->setColumnWidth($width, $i + 1);
        }

        $this->letterhead($writer, $report, $last, count($report->tables) > 1 ? $table->title : null);
        $this->blank($writer);

        if ($first && $report->summary !== []) {
            $this->summary($writer, $report, $widths);
            $this->blank($writer);
        }

        $top = $this->row + 1;
        $header = $this->headerRows($writer, $columns, $top);

        $sheet->setSheetView((new SheetView)->setShowGridLines(false)->setFreezeRow($header + 1));
        $sheet->setPrintTitleRows('$'.$top.':$'.$header);

        $count = 0;
        foreach ($table->items() as $item) {
            $cells = [new Cell\NumericCell($count + 1, $this->style('no'))];
            foreach ($columns as $column) {
                $value = Formatter::typed(($column->value)($item), $column->type);
                $cells[] = $this->cell($value, $column->type, $this->style('data:'.$column->type->value.($column->wrap ? ':wrap' : '')));
            }
            $writer->addRow(new Row($cells));
            $count++;
        }
        $this->row += $count;

        if ($count === 0) {
            $writer->addRow(new Row([Cell::fromValue($table->emptyText, $this->style('empty'))]));
            $this->merge(++$this->row, 0, $last);
        } else {
            $sheet->setAutoFilter(new AutoFilter(0, $header, $last, $header + $count));

            if ($table->hasTotals()) {
                $this->totalRow($writer, $columns, $header, $count);
            }
        }

        if ($first && $report->notes !== []) {
            $this->blank($writer);
            foreach ($report->notes as $note) {
                $writer->addRow($this->noteRow($note, array_sum($widths)));
                $this->merge(++$this->row, 0, $last);
            }
        }

        $this->signature($writer, $report, $widths);
    }

    /**
     * Kepala tabel: satu baris, atau dua baris bila ada kolom berkelompok (judul kelompok digabung mendatar di baris
     * atas; No dan kolom tanpa kelompok digabung tegak). Mengembalikan nomor baris kepala terakhir.
     *
     * @param  list<Column>  $columns
     * @param  int<1, max>  $top
     * @return int<1, max>
     */
    private function headerRows(Writer $writer, array $columns, int $top): int
    {
        $groups = Table::headerGroups($columns);
        $labels = fn () => array_map(fn (Column $c) => Cell\StringCell::fromValue($c->label, $this->style('header')), $columns);

        if ($groups === null) {
            $writer->addRow((new Row([Cell\StringCell::fromValue('No', $this->style('header')), ...$labels()]))->setHeight(30));

            return $this->row = $top;
        }

        $upper = [Cell\StringCell::fromValue('No', $this->style('header'))];
        $lower = [Cell\StringCell::fromValue('', $this->style('header'))];
        foreach ($groups as $group) {
            for ($i = $group['start']; $i < $group['start'] + $group['span']; $i++) {
                $first = $i === $group['start'];
                $upper[] = Cell\StringCell::fromValue($group['label'] === null ? $columns[$i]->label : ($first ? mb_strtoupper($group['label']) : ''), $this->style('header'));
                $lower[] = Cell\StringCell::fromValue($group['label'] === null ? '' : $columns[$i]->label, $this->style('header'));
            }
        }
        $writer->addRow((new Row($upper))->setHeight(18));
        $writer->addRow((new Row($lower))->setHeight(30));

        $this->options->mergeCells(0, $top, 0, $top + 1, $this->sheetIndex);
        foreach ($groups as $group) {
            $column = $group['start'] + 1;
            if ($group['label'] === null) {
                $this->options->mergeCells($column, $top, $column, $top + 1, $this->sheetIndex);
            } elseif ($group['span'] > 1) {
                $this->merge($top, $column, $column + $group['span'] - 1);
            }
        }

        return $this->row = $top + 1;
    }

    /**
     * Baris 1–3: nama koperasi, judul (huruf besar), dan info periode/filter/tanggal unduh; digabung selebar tabel.
     */
    private function letterhead(Writer $writer, Report $report, int $last, ?string $subtitle): void
    {
        $info = [];
        if ($report->period !== null) {
            $info[] = 'Periode: '.$report->period;
        }
        foreach ($report->filters as $label => $value) {
            $info[] = "{$label}: {$value}";
        }
        $info[] = 'Tanggal Unduh: '.Formatter::now()->format('d/m/Y H:i').' WIB'.($report->printedBy ? ' oleh '.$report->printedBy : '');

        $lines = [
            [ReportExport::letterhead()['cooperative'], 'kop', 22],
            [mb_strtoupper($report->title.($subtitle !== null ? ' — '.$subtitle : '')), 'title', 20],
            [implode('  |  ', $info), 'info', 15],
        ];

        foreach ($lines as [$text, $style, $height]) {
            $writer->addRow((new Row([Cell\StringCell::fromValue($text, $this->style($style))]))->setHeight($height));
            $this->merge(++$this->row, 0, $last);
        }
    }

    /**
     * Ringkasan di atas tabel: label digabung di kolom-kolom awal dan nilai di kolom berikutnya, agar tidak terpotong
     * oleh kolom sempit seperti No.
     *
     * @param  list<float>  $widths
     */
    private function summary(Writer $writer, Report $report, array $widths): void
    {
        $last = count($widths) - 1;
        $labelEnd = min(max(0, $last - 1), $this->spanFrom($widths, 0, 30));
        $valueEnd = max($labelEnd + 1, min($last, $this->spanFrom($widths, $labelEnd + 1, 16)));

        foreach ($report->summary as $item) {
            $cells = $this->blankCells($last, 'summaryLabel');
            $cells[0] = Cell\StringCell::fromValue($item['label'], $this->style('summaryLabel'));
            $cells[$labelEnd + 1] = $this->cell(Formatter::typed($item['value'], $item['type']), $item['type'], $this->style('summaryValue:'.$item['type']->value));
            for ($i = $labelEnd + 2; $i <= $valueEnd; $i++) {
                $cells[$i] = Cell\StringCell::fromValue('', $this->style('summaryValue:'.$item['type']->value));
            }
            $writer->addRow(new Row(array_slice($cells, 0, $valueEnd + 1)));
            $this->row++;
            if ($labelEnd > 0) {
                $this->merge($this->row, 0, $labelEnd);
            }
            if ($valueEnd > $labelEnd + 1) {
                $this->merge($this->row, $labelEnd + 1, $valueEnd);
            }
        }
    }

    /**
     * @param  list<Column>  $columns
     */
    private function totalRow(Writer $writer, array $columns, int $header, int $count): void
    {
        $cells = [];
        $labelEnd = null;
        foreach ($columns as $i => $column) {
            if ($column->total) {
                $labelEnd ??= $i;
                $letter = $this->letter($i + 1);
                $cells[] = new Cell\FormulaCell("=SUBTOTAL(9,{$letter}".($header + 1).":{$letter}".($header + $count).')', $this->style('total:'.$column->type->value));
            } else {
                $cells[] = Cell\StringCell::fromValue('', $this->style('totalLabel'));
            }
        }

        // Label menempati kolom No sampai sebelum kolom total pertama.
        $labelEnd ??= count($columns);
        $writer->addRow((new Row([Cell\StringCell::fromValue('TOTAL KESELURUHAN', $this->style('totalLabel')), ...$cells]))->setHeight(20));
        $this->row++;
        if ($labelEnd > 0) {
            $this->merge($this->row, 0, $labelEnd);
        }
    }

    /**
     * Tanda tangan di kanan bawah ("Malang, 10 Desember 2026" / jabatan / ruang / nama) dan blok "Mengetahui" di kiri
     * bila diminta. Setiap blok digabung beberapa kolom agar teks tidak terpotong.
     *
     * @param  list<float>  $widths
     */
    private function signature(Writer $writer, Report $report, array $widths): void
    {
        $sign = $report->signature();
        $last = count($widths) - 1;

        $rightStart = $last;
        $sum = $widths[$last];
        while ($rightStart > 0 && $sum < 30) {
            $sum += $widths[--$rightStart];
        }
        $leftEnd = $this->spanFrom($widths, 0, 30);
        if ($sign['approver'] !== null && $leftEnd >= $rightStart) {
            $leftEnd = max(0, intdiv($last - 1, 2));
            $rightStart = $leftEnd + 1;
        }

        $lines = [
            [$sign['approver_lead'], $sign['place_date'], 'sign', 15],
            [$sign['approver'] ?? '', $sign['title'].',', 'sign', 15],
            ['', '', 'sign', 48],
            ['( .................................... )', $sign['name'] !== '' ? $sign['name'] : '( .................................... )', 'sign', 15],
        ];

        $this->blank($writer);
        foreach ($lines as $i => [$left, $right, $style, $height]) {
            $cells = $this->blankCells($last, 'plain');
            if ($sign['approver'] !== null) {
                $cells[0] = Cell\StringCell::fromValue($left, $this->style($style));
            }
            $cells[$rightStart] = Cell\StringCell::fromValue($right, $this->style($i === 3 && $sign['name'] !== '' ? 'signName' : $style));
            $writer->addRow((new Row($cells))->setHeight($height));
            $this->row++;
            if ($sign['approver'] !== null && $leftEnd > 0) {
                $this->merge($this->row, 0, $leftEnd);
            }
            if ($rightStart < $last) {
                $this->merge($this->row, $rightStart, $last);
            }
        }
    }

    /**
     * Indeks kolom terakhir (mulai dari $start) yang membuat jumlah lebar mencapai $min karakter.
     *
     * @param  list<float>  $widths
     */
    private function spanFrom(array $widths, int $start, float $min): int
    {
        $end = $start;
        $sum = $widths[$start] ?? 0;
        while ($end < count($widths) - 1 && $sum < $min) {
            $sum += $widths[++$end];
        }

        return $end;
    }

    /**
     * @return list<Cell>
     */
    private function blankCells(int $last, string $style): array
    {
        return array_map(fn () => Cell\StringCell::fromValue('', $this->style($style)), range(0, $last));
    }

    private function blank(Writer $writer): void
    {
        $writer->addRow(Row::fromValues([]));
        $this->row++;
    }

    /**
     * Baris catatan yang digabung selebar tabel. Excel tidak menyesuaikan tinggi sel gabungan sendiri,
     * jadi tingginya diperkirakan dari panjang teks dan lebar tabel (karakter).
     */
    private function noteRow(string $note, float $widthChars): Row
    {
        $lines = max(1, (int) ceil(mb_strlen($note) / max(20, $widthChars * 1.15)));

        return (new Row([Cell\StringCell::fromValue($note, $this->style('note'))]))->setHeight(13 * $lines + 2);
    }

    /**
     * Gabungkan kolom $from sampai $to (0-based) pada satu baris (1-based) di sheet aktif.
     */
    private function merge(int $row, int $from, int $to): void
    {
        $this->options->mergeCells(max(0, $from), max(1, $row), max(0, $to), max(1, $row), $this->sheetIndex);
    }

    private function cell(int|float|string|DateTimeImmutable|null $value, ColumnType $type, Style $style): Cell
    {
        return match (true) {
            $value === null => Cell\EmptyCell::fromValue(null, $style),
            $value instanceof DateTimeImmutable => new Cell\DateTimeCell($value, $style),
            is_int($value), is_float($value) => new Cell\NumericCell($value, $style),
            // Teks selalu StringCell: nilai yang diawali "=" tidak pernah menjadi rumus.
            default => new Cell\StringCell($value, $style),
        };
    }

    private function style(string $key): Style
    {
        return $this->styles[$key] ??= $this->makeStyle($key);
    }

    private function makeStyle(string $key): Style
    {
        $parts = explode(':', $key);
        $kind = $parts[0];
        $type = isset($parts[1]) ? ColumnType::tryFrom($parts[1]) : null;
        $style = (new Style)->setFontName('Arial')->setFontSize(9)->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $grid = new Border(
            new BorderPart(Border::BOTTOM, self::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::TOP, self::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::LEFT, self::BLACK, Border::WIDTH_THIN),
            new BorderPart(Border::RIGHT, self::BLACK, Border::WIDTH_THIN),
        );

        switch ($kind) {
            case 'kop':
                return $style->setFontSize(14)->setFontBold()->setCellAlignment(CellAlignment::CENTER);
            case 'title':
                return $style->setFontSize(13)->setFontBold()->setCellAlignment(CellAlignment::CENTER);
            case 'info':
                return $style->setCellAlignment(CellAlignment::CENTER);
            case 'note':
                return $style->setFontSize(8)->setFontItalic()->setShouldWrapText();
            case 'plain':
                return $style;
            case 'sign':
                return $style->setFontSize(10)->setCellAlignment(CellAlignment::CENTER);
            case 'signName':
                return $style->setFontSize(10)->setFontBold()->setFontUnderline()->setCellAlignment(CellAlignment::CENTER);
            case 'empty':
                return $style->setFontItalic()->setCellAlignment(CellAlignment::CENTER)->setBorder($grid);
            case 'header':
                return $style->setFontBold()->setBackgroundColor(self::GREY)->setShouldWrapText()
                    ->setCellAlignment(CellAlignment::CENTER)->setBorder($grid);
            case 'no':
                return $style->setCellAlignment(CellAlignment::CENTER)->setBorder($grid);
            case 'summaryLabel':
                return $style->setBackgroundColor(self::GREY)->setBorder($grid);
            case 'summaryValue':
                return $this->typed($style->setFontBold()->setBorder($grid), $type);
            case 'totalLabel':
                return $style->setFontBold()->setBackgroundColor(self::GREY)->setBorder($grid);
            case 'total':
                return $this->typed($style->setFontBold()->setBackgroundColor(self::GREY)->setBorder($grid), $type);
            default: // data
                $style->setBorder($grid);
                if (($parts[2] ?? '') === 'wrap') {
                    $style->setShouldWrapText();
                }

                return $this->typed($style, $type);
        }
    }

    private function typed(Style $style, ?ColumnType $type): Style
    {
        if ($type === null) {
            return $style;
        }

        $format = $type->excelFormat();
        if ($format !== '@') {
            $style->setFormat($format);
        }

        return $style->setCellAlignment(match (true) {
            $type->isNumeric() => CellAlignment::RIGHT,
            in_array($type, [ColumnType::Date, ColumnType::DateTime, ColumnType::Period, ColumnType::Boolean], true) => CellAlignment::CENTER,
            default => CellAlignment::LEFT,
        });
    }

    private function sheetName(string $title): string
    {
        $name = trim((string) preg_replace('/[\[\]\:\*\?\/\\\\]+/', ' ', $title));

        return mb_substr($name === '' ? 'Data' : $name, 0, 31);
    }

    private function letter(int $index): string
    {
        $letters = '';
        $index++;
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $index = intdiv($index - $mod, 26);
        }

        return $letters;
    }

    private function escapeHeader(string $text): string
    {
        return str_replace('&', '&&', $text);
    }
}
