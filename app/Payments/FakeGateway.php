<?php

namespace App\Payments;

use App\Enums\ErrorCode;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;

/**
 * Gateway tiruan untuk pengembangan lokal dan test: transaksi disimpan di cache dan dilunasi
 * lewat `php artisan payments:simulate`. Tidak pernah dipakai di production.
 */
class FakeGateway implements PaymentGateway
{
    public function __construct(private readonly Repository $cache) {}

    public function name(): string
    {
        return 'fake';
    }

    public function createQris(string $orderId, int $amount, Carbon $expiresAt): GatewayTransaction
    {
        $this->cache->put($this->key($orderId), ['status' => PaymentStatus::Pending->value, 'amount' => $amount], now()->addDay());

        return $this->status($orderId);
    }

    public function status(string $orderId): GatewayTransaction
    {
        $state = $this->state($orderId);
        $status = PaymentStatus::from($state['status']);

        return new GatewayTransaction($status, $status->value, $state['amount'], "fake-{$orderId}", "FAKE-QRIS|{$orderId}|{$state['amount']}", null, $state);
    }

    public function cancel(string $orderId): GatewayTransaction
    {
        if ($this->state($orderId)['status'] === PaymentStatus::Pending->value) {
            $this->simulate($orderId, PaymentStatus::Cancelled);
        }

        return $this->status($orderId);
    }

    public function verifyNotification(array $payload): bool
    {
        return false;
    }

    /**
     * Mengubah status transaksi tiruan, mis. menandai lunas. Nominal dapat diganti untuk menguji selisih.
     */
    public function simulate(string $orderId, PaymentStatus $status, ?int $amount = null): void
    {
        $state = $this->state($orderId);
        $this->cache->put($this->key($orderId), ['status' => $status->value, 'amount' => $amount ?? $state['amount']], now()->addDay());
    }

    /**
     * @return array{status: string, amount: int}
     */
    private function state(string $orderId): array
    {
        $state = $this->cache->get($this->key($orderId));

        if (! is_array($state) || ! is_string($state['status'] ?? null) || ! is_int($state['amount'] ?? null)) {
            throw new BusinessException(ErrorCode::PaymentGatewayError, "Transaksi {$orderId} tidak ada di gateway tiruan.", 502);
        }

        return ['status' => $state['status'], 'amount' => $state['amount']];
    }

    private function key(string $orderId): string
    {
        return "fake-gateway:{$orderId}";
    }
}
