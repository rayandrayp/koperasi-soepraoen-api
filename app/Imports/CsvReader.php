<?php

namespace App\Imports;

use Illuminate\Validation\ValidationException;

/**
 * Membaca CSV dari Excel/LibreOffice: pemisah koma atau titik koma, UTF-8 (boleh BOM)
 * atau Windows-1252. Judul kolom dinormalkan: huruf kecil, spasi menjadi garis bawah.
 */
class CsvReader
{
    public const MAX_ROWS = 5000;

    /**
     * @return array{headers: list<string>, rows: list<array{line: int, values: array<string, string>}>}
     */
    public function read(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $firstLine = strtok($content, "\r\n");
        if ($firstLine === false || trim($firstLine) === '') {
            throw ValidationException::withMessages(['file' => ['Berkas kosong atau tidak memiliki baris judul.']]);
        }

        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => ['Berkas tidak dapat dibaca.']]);
        }
        fwrite($stream, $content);
        rewind($stream);

        $headers = [];
        $rows = [];
        $line = 0;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;
            $cells = array_map(fn ($cell) => trim((string) $cell), $cells);

            if ($line === 1) {
                $headers = array_map(fn (string $header) => str_replace(' ', '_', mb_strtolower($header)), $cells);

                continue;
            }

            if (implode('', $cells) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);
                throw ValidationException::withMessages(['file' => ['Berkas melebihi '.self::MAX_ROWS.' baris data.']]);
            }

            $values = [];
            foreach ($headers as $index => $header) {
                $values[$header] = $cells[$index] ?? '';
            }

            $rows[] = ['line' => $line, 'values' => $values];
        }

        fclose($stream);

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['Berkas tidak berisi baris data.']]);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }
}
