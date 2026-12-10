<?php

namespace App\Http\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Paginasi dan pengurutan seragam untuk endpoint daftar: ?per_page=25&sort=-created_at.
 */
final class ListQuery
{
    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /**
     * @param  list<string>  $sortable
     * @return array<string, mixed>
     */
    public static function rules(array $sortable): array
    {
        $options = array_merge($sortable, array_map(fn (string $field) => "-{$field}", $sortable));

        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'page' => ['sometimes', 'integer', 'min:1'],
            'sort' => ['sometimes', 'string', 'in:'.implode(',', $options)],
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function sort(Builder $query, FormRequest $request, string $default): Builder
    {
        $sort = $request->string('sort', $default)->value();
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        return $query->orderBy(ltrim($sort, '-'), $direction)->orderBy('id', $direction);
    }

    public static function perPage(FormRequest $request): int
    {
        return $request->integer('per_page', self::DEFAULT_PER_PAGE);
    }
}
