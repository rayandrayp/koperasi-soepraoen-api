<?php

namespace App\Http\Requests\MasterData;

use App\Models\WorkUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WorkUnitRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('work_unit');
        $required = $current instanceof WorkUnit ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:100', Rule::unique('work_units', 'name')->ignore($current instanceof WorkUnit ? $current->id : null)],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
