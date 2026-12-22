<?php

namespace App\Http\Requests\MasterData;

use App\Models\Rank;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RankRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('rank');
        $required = $current instanceof Rank ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:50', Rule::unique('ranks', 'name')->ignore($current instanceof Rank ? $current->id : null)],
            /** Urutan tampil (mengikuti dropdown USIPA). */
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            /** Nominal potongan per pangkat di USIPA (rupiah); null bila tidak ada. */
            'deduction_amount' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
