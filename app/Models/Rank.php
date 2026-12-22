<?php

namespace App\Models;

use Database\Factories\RankFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Pangkat (master dari USIPA).
 *
 * @property int $id
 * @property string $name
 * @property int $sort_order
 * @property int|null $deduction_amount
 * @property int|null $credit_limit batas kredit belanja bawaan anggota berpangkat ini
 * @property bool $is_active
 */
#[Fillable(['name', 'sort_order', 'deduction_amount', 'credit_limit', 'is_active'])]
class Rank extends Model
{
    /** @use HasFactory<RankFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'deduction_amount' => 'integer',
            'credit_limit' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
