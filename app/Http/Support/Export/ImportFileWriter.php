<?php

namespace App\Http\Support\Export;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Excel polos untuk diunggah ke fitur Import aplikasi lain (berkas USIPA, E3): tanpa kop, tanda tangan, atau kolom No,
 * agar baris judul kolom tepat berada di baris yang dibaca pengimpor. Teks selalu ditulis sebagai teks
 * (NRP 18 digit tidak berubah menjadi angka ilmiah, teks berawalan "=" tidak menjadi rumus); bilangan sebagai bilangan.
 */
final class ImportFileWriter
{
    /**
     * `intro` = baris teks di atas judul kolom (judul/petunjuk template), satu sel per baris.
     *
     * @param  list<array{name: string, intro?: list<string>, headers: list<string>, rows: iterable<list<string|int|float>>}>  $sheets
     */
    public static function download(string $filename, array $sheets): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $bold = (new Style)->setFontBold();

        $writer = new Writer;
        $writer->openToFile($path);

        foreach ($sheets as $index => $sheet) {
            if ($index > 0) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName($sheet['name']);

            foreach ($sheet['intro'] ?? [] as $line) {
                $writer->addRow(new Row([new Cell\StringCell($line, null)]));
            }
            $writer->addRow(new Row(array_map(fn (string $h) => new Cell\StringCell($h, $bold), $sheet['headers'])));

            foreach ($sheet['rows'] as $row) {
                $writer->addRow(new Row(array_map(
                    fn (string|int|float $v) => is_string($v) ? new Cell\StringCell($v, null) : new Cell\NumericCell($v, null),
                    $row,
                )));
            }
        }

        $writer->close();

        return response()->download($path, $filename, ['Content-Type' => ExportFormat::Xlsx->contentType()])->deleteFileAfterSend();
    }
}
