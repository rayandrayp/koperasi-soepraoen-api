<?php

namespace App\Http\Requests\Import;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListImportsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(ImportType::class)],
            'status' => ['sometimes', Rule::enum(ImportStatus::class)],
            ...ListQuery::rules(['created_at']),
        ];
    }
}
