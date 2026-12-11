<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * Nama jenis objek audit untuk API. Model di morph map tersimpan dengan aliasnya (mis. `sale`),
 * model lain dengan nama kelas lengkap; keduanya ditampilkan sebagai nama pendek snake_case (mis. `member`).
 */
final class AuditSubject
{
    public static function alias(?string $storedType): ?string
    {
        if ($storedType === null) {
            return null;
        }

        if (Relation::getMorphedModel($storedType) !== null) {
            return $storedType;
        }

        return Str::snake(class_basename($storedType));
    }

    /**
     * Nilai `auditable_type` yang mungkin tersimpan untuk satu nama pendek.
     *
     * @return list<string>
     */
    public static function storedTypes(string $alias): array
    {
        $types = [$alias, 'App\\Models\\'.Str::studly($alias)];
        $mapped = Relation::getMorphedModel($alias);

        if ($mapped !== null) {
            $types[] = $mapped;
        }

        return array_values(array_unique($types));
    }
}
