<?php

namespace App\Payments;

use App\Exceptions\BusinessException;
use Illuminate\Support\Carbon;

/**
 * Payment gateway untuk QRIS. Kegagalan komunikasi dilempar sebagai BusinessException
 * `PAYMENT_GATEWAY_ERROR` (502).
 */
interface PaymentGateway
{
    /**
     * Nama penyedia yang disimpan di `payments.provider`.
     */
    public function name(): string;

    /**
     * @throws BusinessException
     */
    public function createQris(string $orderId, int $amount, Carbon $expiresAt): GatewayTransaction;

    /**
     * Status transaksi langsung dari gateway (sumber kebenaran status lunas).
     *
     * @throws BusinessException
     */
    public function status(string $orderId): GatewayTransaction;

    /**
     * Membatalkan transaksi yang belum dibayar. Bila gateway menolak karena transaksi sudah
     * berubah (mis. telanjur lunas), mengembalikan status terkini.
     *
     * @throws BusinessException
     */
    public function cancel(string $orderId): GatewayTransaction;

    /**
     * Memeriksa keaslian notifikasi (webhook).
     *
     * @param  array<string, mixed>  $payload
     */
    public function verifyNotification(array $payload): bool;
}
