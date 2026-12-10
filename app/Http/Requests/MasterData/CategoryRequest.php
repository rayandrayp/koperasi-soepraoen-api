<?php

namespace App\Http\Requests\MasterData;

use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CategoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('category');
        $required = $current instanceof Category ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', Rule::unique('categories', 'name')->ignore($current instanceof Category ? $current->id : null)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
