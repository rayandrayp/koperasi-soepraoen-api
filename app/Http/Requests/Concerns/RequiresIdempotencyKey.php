<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Validation\Validator;

/**
 * Header `Idempotency-Key` wajib untuk operasi yang menggerakkan uang (docs/spec.md bagian 5).
 */
trait RequiresIdempotencyKey
{
    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $key = $this->header('Idempotency-Key');

            if (! is_string($key) || preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $key) !== 1) {
                $validator->errors()->add('Idempotency-Key', 'Header Idempotency-Key wajib diisi (8–100 karakter: huruf, angka, titik, titik dua, garis bawah, atau tanda hubung), mis. UUID.');
            }
        }];
    }

    public function idempotencyKey(): string
    {
        return (string) $this->header('Idempotency-Key');
    }
}
