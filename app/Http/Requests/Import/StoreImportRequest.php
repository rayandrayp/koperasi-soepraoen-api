<?php

namespace App\Http\Requests\Import;

use Illuminate\Foundation\Http\FormRequest;

class StoreImportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** CSV (pemisah koma atau titik koma, UTF-8), maksimal 2 MB dan 5.000 baris. */
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ];
    }
}
