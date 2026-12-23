<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Sinkron bertahap API bridging: `updated_since` + kursor pada urutan stabil (kolom waktu, id).
 *
 * Kursor dipakai karena halaman bernomor bisa melompati baris yang berubah di tengah sinkron. Baris yang berubah
 * pindah ke ujung urutan, sehingga tetap terambil di halaman berikutnya.
 */
final class SyncCursor
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 500;

    /**
     * Baris yang bertanda waktu sebelum permintaan bisa baru selesai disimpan sesudahnya (mis. posting potong gaji);
     * `server_time` endpoint sinkron dimundurkan sebanyak ini agar sinkron berikutnya mengambil ulang baris-baris itu.
     */
    public const OVERLAP_MINUTES = 5;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{items: Collection<int, TModel>, next_cursor: string|null, has_more: bool}
     */
    public static function page(Builder $query, ?string $updatedSince, ?string $cursor, int $limit, string $column = 'updated_at'): array
    {
        $table = $query->getModel()->getTable();
        $timeColumn = "{$table}.{$column}";
        $idColumn = "{$table}.id";

        if ($updatedSince !== null) {
            $query->where($timeColumn, '>=', CarbonImmutable::parse($updatedSince)->utc());
        }

        if ($cursor !== null) {
            [$time, $id] = self::decode($cursor);
            $query->where(fn ($q) => $q->where($timeColumn, '>', $time)
                ->orWhere(fn ($q) => $q->where($timeColumn, $time)->where($idColumn, '>', $id)));
        }

        $rows = $query->orderBy($timeColumn)->orderBy($idColumn)->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->values();
        $last = $items->last();

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null ? self::encode($last, $column) : null,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Halaman berurut id tanpa filter waktu, untuk data posisi (mis. saldo per anggota).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{items: Collection<int, TModel>, next_cursor: string|null, has_more: bool}
     */
    public static function byId(Builder $query, ?string $cursor, int $limit): array
    {
        $idColumn = $query->getModel()->getTable().'.id';

        if ($cursor !== null) {
            $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);
            if (! is_array($decoded) || count($decoded) !== 1 || ! is_int($decoded[0]) || $decoded[0] < 1) {
                throw ValidationException::withMessages(['cursor' => 'Kursor tidak valid; mulai ulang sinkron tanpa kursor.']);
            }
            $query->where($idColumn, '>', $decoded[0]);
        }

        $rows = $query->orderBy($idColumn)->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $items = $rows->take($limit)->values();
        $last = $items->last();

        return [
            'items' => $items,
            'next_cursor' => $hasMore && $last !== null ? rtrim(strtr(base64_encode((string) json_encode([$last->getKey()])), '+/', '-_'), '=') : null,
            'has_more' => $hasMore,
        ];
    }

    private static function encode(Model $row, string $column): string
    {
        $time = $row->getAttribute($column);
        $time = $time instanceof \DateTimeInterface ? CarbonImmutable::instance($time)->utc()->format('Y-m-d H:i:s') : (string) $time;

        return rtrim(strtr(base64_encode((string) json_encode([$time, $row->getKey()])), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: int}
     */
    private static function decode(string $cursor): array
    {
        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true);

        if (! is_array($decoded) || count($decoded) !== 2
            || ! is_string($decoded[0]) || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $decoded[0]) !== 1
            || ! is_int($decoded[1]) || $decoded[1] < 1) {
            throw ValidationException::withMessages(['cursor' => 'Kursor tidak valid; mulai ulang sinkron tanpa kursor.']);
        }

        return [$decoded[0], $decoded[1]];
    }
}
