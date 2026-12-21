<?php

namespace App\Http\Support\Export;

use Closure;

/**
 * Satu kolom ekspor. `csv` = judul kolom di CSV (snake_case, stabil untuk diolah mesin; null = tidak ada di CSV);
 * `label` = judul kolom di Excel/PDF. `total` = baris total menjumlahkan kolom ini.
 */
final class Column
{
    /** Judul kelompok di atas beberapa kolom berurutan (kepala tabel dua baris), mis. "Mutasi Stok Barang". */
    public ?string $group = null;

    /** Tampil di Excel (dan CSV) tetapi tidak di PDF, mis. Jatuh Tempo di riwayat belanja PUSKOPAD. */
    public bool $excelOnly = false;

    /**
     * @param  Closure(mixed): mixed  $value
     */
    private function __construct(
        public readonly ?string $csv,
        public readonly string $label,
        public readonly ColumnType $type,
        public readonly Closure $value,
        public bool $total = false,
        public ?float $width = null,
        public bool $inDocument = true,
        public bool $wrap = false,
    ) {}

    /**
     * @param  callable(mixed): mixed  $value
     */
    public static function make(?string $csv, string $label, ColumnType $type, callable $value): self
    {
        return new self($csv, $label, $type, Closure::fromCallable($value));
    }

    public static function text(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Text, $value);
    }

    public static function code(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Code, $value);
    }

    public static function integer(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Integer, $value);
    }

    public static function money(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Money, $value);
    }

    public static function date(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Date, $value);
    }

    public static function dateTime(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::DateTime, $value);
    }

    public static function period(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Period, $value);
    }

    public static function boolean(?string $csv, string $label, callable $value): self
    {
        return self::make($csv, $label, ColumnType::Boolean, $value);
    }

    public function withTotal(): self
    {
        $this->total = true;

        return $this;
    }

    public function width(float $width): self
    {
        $this->width = $width;

        return $this;
    }

    /** Hanya di CSV (mis. kolom keterangan yang sudah tampil di kepala Excel/PDF). */
    public function csvOnly(): self
    {
        $this->inDocument = false;

        return $this;
    }

    public function group(string $title): self
    {
        $this->group = $title;

        return $this;
    }

    public function excelOnly(): self
    {
        $this->excelOnly = true;

        return $this;
    }

    /** Teks panjang: dibungkus di Excel dan PDF. */
    public function wrap(): self
    {
        $this->wrap = true;

        return $this;
    }

    public function widthOrDefault(): float
    {
        return $this->width ?? max($this->type->defaultWidth(), min(40, mb_strlen($this->label) + 3));
    }
}
