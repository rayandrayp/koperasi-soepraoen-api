<?php

namespace App\Payments;

use App\Enums\ErrorCode;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Midtrans Core API (QRIS). Autentikasi Basic dengan server key sebagai username dan password kosong.
 * Signature notifikasi = SHA-512(order_id + status_code + gross_amount + server key).
 */
class MidtransGateway implements PaymentGateway
{
    public function __construct(
        private readonly string $serverKey,
        private readonly bool $isProduction,
        private readonly string $acquirer,
    ) {}

    public function name(): string
    {
        return 'midtrans';
    }

    public function createQris(string $orderId, int $amount, Carbon $expiresAt): GatewayTransaction
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/v2/charge', [
            'payment_type' => 'qris',
            'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $amount],
            'qris' => ['acquirer' => $this->acquirer],
        ]));

        return $this->transaction($response, requireStatus: true);
    }

    public function status(string $orderId): GatewayTransaction
    {
        return $this->transaction($this->send(fn (PendingRequest $http) => $http->get('/v2/'.rawurlencode($orderId).'/status')), requireStatus: true);
    }

    public function cancel(string $orderId): GatewayTransaction
    {
        $response = $this->send(fn (PendingRequest $http) => $http->post('/v2/'.rawurlencode($orderId).'/cancel'));
        $transaction = $this->transaction($response, requireStatus: false);

        // Pembatalan ditolak (mis. telanjur lunas atau sudah kedaluwarsa): ambil status terkini.
        return $transaction->status === null ? $this->status($orderId) : $transaction;
    }

    public function verifyNotification(array $payload): bool
    {
        $fields = [];
        foreach (['order_id', 'status_code', 'gross_amount', 'signature_key'] as $field) {
            if (! isset($payload[$field]) || ! is_string($payload[$field])) {
                return false;
            }
            $fields[$field] = $payload[$field];
        }

        if ($this->serverKey === '') {
            return false;
        }

        $expected = hash('sha512', $fields['order_id'].$fields['status_code'].$fields['gross_amount'].$this->serverKey);

        return hash_equals($expected, $fields['signature_key']);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        if ($this->serverKey === '') {
            throw $this->error('Server key Midtrans belum diatur.');
        }

        $http = Http::baseUrl($this->isProduction ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com')
            ->withBasicAuth($this->serverKey, '')
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(15);

        try {
            return $call($http);
        } catch (ConnectionException $e) {
            Log::warning('Midtrans tidak dapat dihubungi.', ['error' => $e->getMessage()]);

            throw $this->error('Payment gateway tidak dapat dihubungi. Coba lagi.');
        }
    }

    private function transaction(Response $response, bool $requireStatus): GatewayTransaction
    {
        /** @var array<string, mixed> $body */
        $body = is_array($response->json()) ? $response->json() : [];
        $rawStatus = is_string($body['transaction_status'] ?? null) ? $body['transaction_status'] : null;

        if ($rawStatus === null) {
            if (! $requireStatus && $response->status() < 500) {
                return new GatewayTransaction(null, '', null, raw: $body);
            }

            Log::warning('Respons Midtrans tidak dikenali.', ['http_status' => $response->status(), 'body' => $body]);
            $message = is_string($body['status_message'] ?? null) ? $body['status_message'] : 'respons tidak dikenali';

            throw $this->error("Payment gateway menolak permintaan: {$message}.");
        }

        return new GatewayTransaction(
            status: self::mapStatus($rawStatus),
            rawStatus: $rawStatus,
            amount: self::parseAmount($body['gross_amount'] ?? null),
            reference: is_string($body['transaction_id'] ?? null) ? $body['transaction_id'] : null,
            qrString: is_string($body['qr_string'] ?? null) ? $body['qr_string'] : null,
            qrUrl: self::qrUrl($body),
            raw: $body,
        );
    }

    private static function mapStatus(string $status): ?PaymentStatus
    {
        return match ($status) {
            'settlement', 'capture' => PaymentStatus::Paid,
            'pending' => PaymentStatus::Pending,
            'expire' => PaymentStatus::Expired,
            'cancel' => PaymentStatus::Cancelled,
            'deny', 'failure' => PaymentStatus::Failed,
            default => null,
        };
    }

    /**
     * `gross_amount` dari Midtrans berupa string dengan dua desimal, mis. `"275000.00"`.
     */
    private static function parseAmount(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^(\d+)(?:\.0{1,2})?$/', $value, $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function qrUrl(array $body): ?string
    {
        $actions = is_array($body['actions'] ?? null) ? $body['actions'] : [];

        foreach ($actions as $action) {
            if (is_array($action) && ($action['name'] ?? null) === 'generate-qr-code' && is_string($action['url'] ?? null)) {
                return $action['url'];
            }
        }

        return null;
    }

    private function error(string $message): BusinessException
    {
        return new BusinessException(ErrorCode::PaymentGatewayError, $message, 502);
    }
}
