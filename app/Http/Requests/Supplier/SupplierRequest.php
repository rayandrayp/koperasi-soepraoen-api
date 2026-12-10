<?php

namespace App\Http\Requests\Supplier;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('supplier');
        $required = $current instanceof Supplier ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150', Rule::unique('suppliers', 'name')->ignore($current instanceof Supplier ? $current->id : null)],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:100'],
            /** Telepon kantor atau HP: angka, spasi, +, -, dan tanda kurung. */
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9+\-\s()]{6,20}$/'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.regex' => 'Nomor telepon hanya boleh berisi angka, spasi, +, -, dan tanda kurung (6–20 karakter).'];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['phone' => 'nomor telepon'];
    }
}
