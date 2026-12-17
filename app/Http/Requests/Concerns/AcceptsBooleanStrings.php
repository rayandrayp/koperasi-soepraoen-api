<?php

namespace App\Http\Requests\Concerns;

/**
 * Menerima `true`/`false` (teks, huruf besar/kecil bebas) untuk field ber-aturan `boolean`.
 *
 * Serialisasi query OpenAPI untuk boolean adalah `true`/`false`, sedangkan aturan `boolean` Laravel
 * hanya menerima `1`/`0`. Nilai diubah menjadi boolean sebelum validasi; nilai lain dibiarkan
 * sehingga tetap ditolak oleh aturan `boolean`.
 */
trait AcceptsBooleanStrings
{
    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach ($this->rules() as $field => $rules) {
            $rules = is_string($rules) ? explode('|', $rules) : (array) $rules;
            if (! in_array('boolean', $rules, true)) {
                continue;
            }

            $value = $this->input($field);
            if (is_string($value) && in_array(strtolower($value), ['true', 'false'], true)) {
                $normalized[$field] = strtolower($value) === 'true';
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }
}
