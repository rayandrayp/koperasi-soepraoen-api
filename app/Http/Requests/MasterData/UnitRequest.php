<?php

namespace App\Http\Requests\MasterData;

use App\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UnitRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('unit');
        $required = $current instanceof Unit ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:50', Rule::unique('units', 'name')->ignore($current instanceof Unit ? $current->id : null)],
            /** Singkatan untuk struk, mis. `pcs`, `kg`. */
            'abbreviation' => ['sometimes', 'nullable', 'string', 'max:20'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
