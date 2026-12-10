<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $import_batch_id
 * @property int $row_number
 * @property array<string, string> $raw
 * @property array<string, mixed>|null $data
 * @property list<string>|null $errors
 * @property bool $is_valid
 * @property int|null $result_id
 */
class ImportRow extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'data' => 'array',
            'errors' => 'array',
            'is_valid' => 'boolean',
        ];
    }
}
