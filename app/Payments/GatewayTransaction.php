<?php

namespace App\Payments;

use App\Enums\PaymentStatus;

/**
 * Hasil panggilan gateway. `status` null bila status gateway tidak berpengaruh pada
 * pembayaran (mis. `refund`); `rawStatus` menyimpan nilai aslinya.
 */
final readonly class GatewayTransaction
{
    /**
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ?PaymentStatus $status,
        public string $rawStatus,
        public ?int $amount,
        public ?string $reference = null,
        public ?string $qrString = null,
        public ?string $qrUrl = null,
        public array $raw = [],
    ) {}
}
