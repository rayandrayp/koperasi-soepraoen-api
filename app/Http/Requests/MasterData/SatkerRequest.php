<?php

namespace App\Http\Requests\MasterData;

use App\Models\Satker;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SatkerRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('satker');
        $required = $current instanceof Satker ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', Rule::unique('satkers', 'name')->ignore($current instanceof Satker ? $current->id : null)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
