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
 * Excel siap pakai: kop, judul, periode/filter, header hijau dibekukan dengan filter kolom, format Rupiah dan tanggal,
 * baris total (SUBTOTAL, ikut menyesuaikan saat difilter), dan pengaturan cetak A4 (muat selebar halaman, header
 * berulang, nomor halaman).
 */
final class XlsxWriter
{
    private const GREEN = '1F4D3A';

    private const GOLD = 'B8913A';

    private const GOLD_SOFT = 'F7EFD9';

    private const ZEBRA = 'F3F6F4';

    private const LINE = 'D3DCD6';

    private const MUTED = '5F6B64';

    private Options $options;

    /** @var array<string, Style> */
    private array $styles = [];

    /** @var int<0, max> */
    private int $sheetIndex = 0;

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

        $first = true;
        $separateSummary = $report->summary !== [];

        if ($separateSummary) {
            $this->summarySheet($writer->getCurrentSheet(), $writer, $report);
            $first = false;
        }

        foreach ($report->tables as $table) {
            if (! $first) {
                $writer->addNewSheetAndMakeItCurrent();
                $this->sheetIndex++;
            }
            $first = false;
            $this->tableSheet($writer->getCurrentSheet(), $writer, $report, $table, notes: ! $separateSummary);
        }

        $writer->close();

        return $path;
    }

    private function summarySheet(Sheet $sheet, Writer $writer, Report $report): void
    {
        $sheet->setName('Ringkasan');
        $sheet->setColumnWidth(36, 1);
        $sheet->setColumnWidth(24, 2);
        $sheet->setSheetView((new SheetView)->setShowGridLines(false));

        $row = $this->letterhead($writer, $report, 1);
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(new Row([Cell::fromValue('Ringkasan', $this->style('section'))]));
        $row += 2;

        foreach ($report->summary as $item) {
            $value = Formatter::typed($item['value'], $item['type']);
            $writer->addRow(new Row([
                Cell\StringCell::fromValue($item['label'], $this->style('summaryLabel')),
                $this->cell($value, $item['type'], $this->style('summaryValue:'.$item['type']->value)),
            ]));
            $row++;
        }

        if ($report->notes !== []) {
            $writer->addRow(Row::fromValues([]));
            $row++;
            foreach ($report->notes as $note) {
                $writer->addRow($this->noteRow($note, 60));
                $this->merge(++$row, 1);
            }
        }

        if (count($report->tables) > 0) {
            $writer->addRow(Row::fromValues([]));
            $titles = implode(', ', array_map(fn (Table $t) => $t->title, $report->tables));
            $writer->addRow(new Row([Cell::fromValue('Rincian ada di sheet: '.$titles.'.', $this->style('note'))]));
            $row += 2;
            $this->merge($row, 1);
        }
    }

    private function tableSheet(Sheet $sheet, Writer $writer, Report $report, Table $table, bool $notes): void
    {
        $columns = $table->documentColumns();
        $last = count($columns) - 1;

        $sheet->setName($this->sheetName($table->title));
        foreach ($columns as $i => $column) {
            $sheet->setColumnWidth($column->widthOrDefault(), $i + 1);
        }

        $row = $this->letterhead($writer, $report, max($last, 1), count($report->tables) > 1 ? $table->title : null);
        $writer->addRow(Row::fromValues([]));
        $row++;

        // Header kolom
        $header = $row + 1;
        $writer->addRow((new Row(array_map(
            fn (Column $c) => Cell\StringCell::fromValue($c->label, $this->style($c->type->isNumeric() ? 'headerRight' : 'header')),
            $columns,
        )))->setHeight(30));
        $row = $header;

        $sheet->setSheetView((new SheetView)->setShowGridLines(false)->setFreezeRow(max(1, $header + 1)));
        $sheet->setPrintTitleRows('$'.$header.':$'.$header);

        $count = 0;
        foreach ($table->items() as $item) {
            $zebra = $count % 2 === 1 ? 'z' : '';
            $cells = [];
            foreach ($columns as $column) {
                $value = Formatter::typed(($column->value)($item), $column->type);
                $cells[] = $this->cell($value, $column->type, $this->style('data:'.$column->type->value.':'.$zebra.($column->wrap ? ':wrap' : '')));
            }
            $writer->addRow(new Row($cells));
            $count++;
        }
        $row += $count;

        if ($count === 0) {
            $writer->addRow(new Row([Cell::fromValue($table->emptyText, $this->style('empty'))]));
            $row++;
            $this->merge($row, $last);
        } else {
            $sheet->setAutoFilter(new AutoFilter(0, max(1, $header), max(0, $last), max(1, $header + $count)));

            if ($table->hasTotals()) {
                $cells = [];
                $labelPlaced = false;
                foreach ($columns as $i => $column) {
                    if ($column->total) {
                        $letter = $this->letter($i);
                        $cells[] = new Cell\FormulaCell("=SUBTOTAL(9,{$letter}".($header + 1).":{$letter}".($header + $count).')', $this->style('total:'.$column->type->value));
                    } elseif (! $labelPlaced) {
                        $cells[] = Cell\StringCell::fromValue('TOTAL', $this->style('totalLabel'));
                        $labelPlaced = true;
                    } else {
                        $cells[] = Cell\StringCell::fromValue('', $this->style('totalLabel'));
                    }
                }
                $writer->addRow((new Row($cells))->setHeight(20));
                $row++;
            }
        }

        if ($notes && $report->notes !== []) {
            $writer->addRow(Row::fromValues([]));
            $row++;
            foreach ($report->notes as $note) {
                $writer->addRow($this->noteRow($note, array_sum(array_map(fn (Column $c) => $c->widthOrDefault(), $columns))));
                $this->merge(++$row, max($last, 1));
            }
        }
    }

    /**
     * Kop + judul + periode + filter + waktu cetak; setiap baris digabung selebar tabel.
     *
     * @return int baris terakhir yang ditulis (1-based)
     */
    private function letterhead(Writer $writer, Report $report, int $lastColumn, int|string|null $subtitle = null): int
    {
        $head = ReportExport::letterhead();
        $lines = [[$head['cooperative'], 'kop']];

        $contact = array_values(array_filter([$head['store'], $head['address'], $head['phone'] !== '' ? 'Telp. '.$head['phone'] : '']));
        if ($contact !== []) {
            $lines[] = [implode(' · ', $contact), 'kopSub'];
        }
        $lines[] = [$report->title.(is_string($subtitle) ? ' — '.$subtitle : ''), 'title'];
        if ($report->period !== null) {
            $lines[] = ['Periode: '.$report->period, 'meta'];
        }
        if ($report->filters !== []) {
            $lines[] = ['Filter: '.implode('; ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys($report->filters), $report->filters)), 'meta'];
        }
        $lines[] = ['Dicetak '.Formatter::now()->format('d/m/Y H:i').' WIB'.($report->printedBy ? ' oleh '.$report->printedBy : ''), 'printed'];

        $row = 0;
        foreach ($lines as [$text, $style]) {
            $writer->addRow((new Row([Cell\StringCell::fromValue($text, $this->style($style))]))->setHeight(match ($style) {
                'kop' => 22, 'title' => 20, default => 15,
            }));
            $row++;
            $this->merge($row, $lastColumn);
        }

        return $row;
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
     * Gabungkan satu baris (1-based) dari kolom A sampai kolom terakhir pada sheet aktif.
     */
    private function merge(int $row, int $lastColumn): void
    {
        $this->options->mergeCells(0, max(1, $row), max(0, $lastColumn), max(1, $row), $this->sheetIndex);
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
        $style = (new Style)->setFontName('Calibri')->setFontSize(10)->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $thin = new Border(
            new BorderPart(Border::BOTTOM, self::LINE, Border::WIDTH_THIN),
            new BorderPart(Border::TOP, self::LINE, Border::WIDTH_THIN),
            new BorderPart(Border::LEFT, self::LINE, Border::WIDTH_THIN),
            new BorderPart(Border::RIGHT, self::LINE, Border::WIDTH_THIN),
        );

        switch ($kind) {
            case 'kop':
                return $style->setFontSize(15)->setFontBold()->setFontColor(self::GREEN);
            case 'kopSub':
                return $style->setFontSize(9)->setFontColor(self::MUTED)->setBorder(new Border(new BorderPart(Border::BOTTOM, self::GOLD, Border::WIDTH_MEDIUM)));
            case 'title':
                return $style->setFontSize(13)->setFontBold()->setFontColor('1A1A1A');
            case 'meta':
                return $style->setFontSize(10)->setFontColor('333333');
            case 'printed':
                return $style->setFontSize(9)->setFontItalic()->setFontColor(self::MUTED);
            case 'section':
                return $style->setFontSize(11)->setFontBold()->setFontColor(self::GREEN);
            case 'note':
                return $style->setFontSize(9)->setFontItalic()->setFontColor(self::MUTED)->setShouldWrapText();
            case 'empty':
                return $style->setFontItalic()->setFontColor(self::MUTED)->setCellAlignment(CellAlignment::CENTER)->setBorder($thin);
            case 'header':
            case 'headerRight':
                return $style->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor(self::GREEN)->setShouldWrapText()
                    ->setCellAlignment($kind === 'headerRight' ? CellAlignment::RIGHT : CellAlignment::LEFT)
                    ->setBorder(new Border(
                        new BorderPart(Border::BOTTOM, self::GOLD, Border::WIDTH_MEDIUM),
                        new BorderPart(Border::LEFT, self::GREEN, Border::WIDTH_THIN),
                        new BorderPart(Border::RIGHT, self::GREEN, Border::WIDTH_THIN),
                        new BorderPart(Border::TOP, self::GREEN, Border::WIDTH_THIN),
                    ));
            case 'summaryLabel':
                return $style->setFontSize(10)->setFontColor('333333')->setBorder(new Border(new BorderPart(Border::BOTTOM, self::LINE, Border::WIDTH_THIN)));
            case 'summaryValue':
                $style->setFontSize(11)->setFontBold()->setBorder(new Border(new BorderPart(Border::BOTTOM, self::LINE, Border::WIDTH_THIN)));

                return $this->typed($style, $type);
            case 'totalLabel':
                return $style->setFontBold()->setBackgroundColor(self::GOLD_SOFT)->setBorder(new Border(
                    new BorderPart(Border::TOP, self::GOLD, Border::WIDTH_MEDIUM),
                    new BorderPart(Border::BOTTOM, self::GOLD, Border::WIDTH_MEDIUM),
                ));
            case 'total':
                $style->setFontBold()->setBackgroundColor(self::GOLD_SOFT)->setBorder(new Border(
                    new BorderPart(Border::TOP, self::GOLD, Border::WIDTH_MEDIUM),
                    new BorderPart(Border::BOTTOM, self::GOLD, Border::WIDTH_MEDIUM),
                ));

                return $this->typed($style, $type);
            default: // data
                $style->setBorder($thin);
                if (($parts[2] ?? '') === 'z') {
                    $style->setBackgroundColor(self::ZEBRA);
                }
                if (($parts[3] ?? '') === 'wrap') {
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
