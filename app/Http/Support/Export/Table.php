<?php

namespace App\Http\Support\Export;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Satu tabel dalam laporan: judul (nama sheet Excel / subjudul PDF), kolom, dan sumber baris.
 * Sumber berupa query (dihitung dulu untuk batas baris, lalu dibaca bertahap) atau daftar biasa.
 */
final class Table
{
    /**
     * Urutan kolom CSV menurut nama kolomnya; kolom yang tidak disebut menyusul sesuai urutan definisi. Dipakai bila
     * urutan Excel/PDF diubah (mis. mengikuti PUSKOPAD) tetapi urutan CSV lama harus tetap.
     *
     * @var list<string>
     */
    public array $csvOrder = [];

    /**
     * @param  list<Column>  $columns
     * @param  EloquentBuilder<*>|QueryBuilder|iterable<mixed>  $source
     */
    public function __construct(
        public readonly string $title,
        public readonly array $columns,
        private readonly EloquentBuilder|QueryBuilder|iterable $source,
        public readonly string $emptyText = 'Tidak ada data pada periode/filter ini.',
    ) {}

    public function count(): ?int
    {
        return match (true) {
            $this->source instanceof EloquentBuilder => $this->source->toBase()->getCountForPagination(),
            $this->source instanceof QueryBuilder => $this->source->getCountForPagination(),
            is_array($this->source) => count($this->source),
            default => null,
        };
    }

    /**
     * @return iterable<mixed>
     */
    public function items(): iterable
    {
        return match (true) {
            $this->source instanceof EloquentBuilder => $this->source->lazy(1000),
            $this->source instanceof QueryBuilder => $this->source->cursor(),
            default => $this->source,
        };
    }

    /**
     * @return list<Column>
     */
    public function documentColumns(ExportFormat $format = ExportFormat::Xlsx): array
    {
        return array_values(array_filter(
            $this->columns,
            fn (Column $c) => $c->inDocument && ! ($c->excelOnly && $format === ExportFormat::Pdf),
        ));
    }

    /**
     * Kelompok kepala tabel: kolom berurutan dengan `group` yang sama digabung. `label` null = kolom tanpa kelompok
     * (judulnya menempati dua baris kepala). Null bila tidak ada kolom berkelompok.
     *
     * @param  list<Column>  $columns
     * @return list<array{label: ?string, start: int<0, max>, span: int<1, max>}>|null
     */
    public static function headerGroups(array $columns): ?array
    {
        if (array_filter($columns, fn (Column $c) => $c->group !== null) === []) {
            return null;
        }

        $groups = [];
        foreach ($columns as $i => $column) {
            $lastIndex = array_key_last($groups);
            if ($column->group !== null && $lastIndex !== null && $groups[$lastIndex]['label'] === $column->group) {
                $groups[$lastIndex]['span']++;

                continue;
            }
            $groups[] = ['label' => $column->group, 'start' => $i, 'span' => 1];
        }

        return $groups;
    }

    /**
     * @return list<Column>
     */
    public function csvColumns(): array
    {
        $columns = array_values(array_filter($this->columns, fn (Column $c) => $c->csv !== null));
        if ($this->csvOrder === []) {
            return $columns;
        }

        $rank = array_flip($this->csvOrder);
        $keyed = array_map(fn (Column $c, int $i) => [$rank[$c->csv] ?? count($rank) + $i, $c], $columns, array_keys($columns));
        usort($keyed, fn (array $a, array $b) => $a[0] <=> $b[0]);

        return array_column($keyed, 1);
    }

    public function hasTotals(): bool
    {
        foreach ($this->documentColumns() as $column) {
            if ($column->total) {
                return true;
            }
        }

        return false;
    }
}
