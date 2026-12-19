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
    public function documentColumns(): array
    {
        return array_values(array_filter($this->columns, fn (Column $c) => $c->inDocument));
    }

    /**
     * @return list<Column>
     */
    public function csvColumns(): array
    {
        return array_values(array_filter($this->columns, fn (Column $c) => $c->csv !== null));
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
