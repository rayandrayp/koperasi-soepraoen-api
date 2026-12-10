<?php

namespace App\Http\Requests\Stocktake;

use App\Enums\StocktakeStatus;
use App\Http\Support\ListQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStocktakesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(StocktakeStatus::class)],
            ...ListQuery::rules(['created_at', 'number']),
        ];
    }
}
