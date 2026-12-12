<?php

namespace App\Http\OpenApi;

use Attribute;
use Dedoc\Scramble\Attributes\Header;

/**
 * Header respons `Idempotent-Replayed` pada endpoint ber-`Idempotency-Key`.
 */
#[Attribute(Attribute::IS_REPEATABLE | Attribute::TARGET_METHOD)]
final class IdempotentReplayedHeader extends Header
{
    public function __construct(int $status)
    {
        parent::__construct(
            'Idempotent-Replayed',
            '`true` bila respons ini hasil pengulangan permintaan dengan `Idempotency-Key` yang sama.',
            type: "'true'|'false'",
            required: true,
            status: $status,
        );
    }
}
