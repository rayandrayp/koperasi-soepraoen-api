<?php

namespace App\Http\OpenApi;

use Attribute;
use Dedoc\Scramble\Attributes\HeaderParameter;

/**
 * Mendokumentasikan header `Idempotency-Key` yang diwajibkan `RequiresIdempotencyKey`.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class IdempotencyKeyHeader extends HeaderParameter
{
    public function __construct()
    {
        parent::__construct(
            'Idempotency-Key',
            'Kunci unik per aksi, 8–100 karakter (huruf, angka, titik, titik dua, garis bawah, tanda hubung), mis. UUID. Kirim ulang dengan kunci dan isi yang sama '
            .'untuk mendapatkan hasil yang sama tanpa diproses dua kali; kunci sama dengan isi berbeda ditolak '
            .'`IDEMPOTENCY_KEY_REUSED` (422).',
            required: true,
            type: 'string',
            example: '3f1c2a9e-8b7d-4c1a-9e2f-5d6b7a8c9d0e',
        );
    }
}
