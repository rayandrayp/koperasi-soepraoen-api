<?php

namespace App\Services;

use App\Enums\ErrorCode;
use App\Enums\PaymentStatus;
use App\Exceptions\BusinessException;
use App\Models\Payment;
use App\Models\PaymentNotification;
use App\Models\User;
use App\Payments\GatewayTransaction;
use App\Payments\PaymentGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pembayaran QRIS lewat gateway. Kasir membuat QRIS untuk sisa tagihan, memantau sampai `paid`,
 * lalu memakainya di `POST /sales`. Status `paid` hanya ditetapkan dari status yang dibaca langsung
 * dari gateway (webhook yang lolos signature selalu dikonfirmasi ulang), tidak pernah dari klien.
 */
class QrisPaymentService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly CashShiftService $shifts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array{0: Payment, 1: bool} pembayaran dan apakah ini hasil pengulangan
     */
    public function create(User $cashier, int $amount, string $idempotencyKey): array
    {
        $existing = $this->findReplay($cashier, $idempotencyKey, $amount);
        if ($existing !== null) {
            return [$existing, true];
        }

        try {
            // Baris dibuat dan di-commit sebelum memanggil gateway agar kunci shift tidak tertahan selama panggilan jaringan.
            $payment = DB::transaction(function () use ($cashier, $amount, $idempotencyKey) {
                $shift = $this->shifts->lockOpenShift($cashier);

                return Payment::create([
                    'order_id' => 'QRS-'.Str::upper((string) Str::ulid()),
                    'provider' => $this->gateway->name(),
                    'payable_type' => $shift->getMorphClass(),
                    'payable_id' => $shift->id,
                    'user_id' => $cashier->id,
                    'amount' => $amount,
                    'status' => PaymentStatus::Pending,
                    'expires_at' => now()->addSeconds((int) config('koperasi.payments.qris_ttl_seconds')),
                    'idempotency_key' => $idempotencyKey,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            /** @var Payment $replay */
            $replay = $this->findReplay($cashier, $idempotencyKey, $amount);

            return [$replay, true];
        }

        try {
            $transaction = $this->gateway->createQris($payment->order_id, $amount, $payment->expires_at);
        } catch (BusinessException $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'closed_at' => now()]);

            throw $e;
        }

        $payment->update([
            'gateway_reference' => $transaction->reference,
            'gateway_status' => $transaction->rawStatus,
            'qr_string' => $transaction->qrString,
            'qr_url' => $transaction->qrUrl,
            'raw_response' => $transaction->raw,
            'last_synced_at' => now(),
        ]);

        return [$payment, false];
    }

    /**
     * Dipanggil saat kasir memantau status. Pembayaran yang masih `pending` ditanyakan ke gateway
     * (dibatasi sync_interval_seconds); yang lewat masa berlaku dibatalkan di gateway. Gangguan gateway
     * tidak menggagalkan pemantauan: status terakhir dikembalikan.
     */
    public function sync(Payment $payment, bool $force = false): Payment
    {
        $interval = (int) config('koperasi.payments.sync_interval_seconds');

        if ($payment->status !== PaymentStatus::Pending
            || (! $force && $payment->last_synced_at !== null && $payment->last_synced_at->gt(now()->subSeconds($interval)))) {
            return $payment;
        }

        try {
            [$payment] = $this->apply($payment, $this->gateway->status($payment->order_id));

            if ($payment->status === PaymentStatus::Pending && $payment->expires_at->isPast()) {
                [$payment] = $this->apply($payment, $this->gateway->cancel($payment->order_id), expiring: true);
            }
        } catch (BusinessException $e) {
            Log::warning('Sinkronisasi status QRIS gagal.', ['payment_id' => $payment->id, 'error' => $e->getMessage()]);
        }

        return $payment;
    }

    public function cancel(Payment $payment): Payment
    {
        if ($payment->status === PaymentStatus::Pending) {
            [$payment] = $this->apply($payment, $this->gateway->cancel($payment->order_id));
        }

        if ($payment->status === PaymentStatus::Paid) {
            throw new BusinessException(ErrorCode::QrisPaymentPaid, 'QRIS sudah dibayar pelanggan; selesaikan penjualan dengan pembayaran ini.', 409);
        }

        return $payment;
    }

    /**
     * Memproses notifikasi gateway: signature diperiksa, lalu status dikonfirmasi langsung ke gateway.
     * Setiap notifikasi disimpan. Notifikasi ganda aman karena status hanya berubah maju.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleNotification(array $payload, ?string $ip): void
    {
        $orderId = is_string($payload['order_id'] ?? null) ? $payload['order_id'] : null;
        $record = fn (string $result, bool $valid, ?Payment $payment = null) => PaymentNotification::create([
            'provider' => $this->gateway->name(),
            'order_id' => $orderId === null ? null : Str::limit($orderId, 97),
            'payment_id' => $payment?->id,
            'signature_valid' => $valid,
            'transaction_status' => is_string($payload['transaction_status'] ?? null) ? Str::limit($payload['transaction_status'], 27) : null,
            'result' => $result,
            'payload' => $payload,
            'ip_address' => $ip,
        ]);

        if (! $this->gateway->verifyNotification($payload)) {
            $record('signature_invalid', false);

            throw new BusinessException(ErrorCode::WebhookSignatureInvalid, 'Signature notifikasi tidak valid.', 403);
        }

        $payment = $orderId === null ? null : Payment::query()->where('order_id', $orderId)->where('provider', $this->gateway->name())->first();

        if ($payment === null) {
            $record('unknown_order', true);

            return;
        }

        try {
            $transaction = $this->gateway->status($payment->order_id);
        } catch (BusinessException $e) {
            // Gateway akan mengirim ulang notifikasi bila respons bukan 2xx.
            $record('gateway_unreachable', true, $payment);

            throw $e;
        }

        [$payment, $changed] = $this->apply($payment, $transaction);
        $record($changed ? 'applied' : 'no_change', true, $payment);
    }

    /**
     * Menerapkan status dari gateway di bawah kunci baris. Status hanya maju; `paid` dari gateway
     * diterima juga setelah pembayaran ditutup (uang sudah diterima, perlu ditindaklanjuti kasir).
     *
     * @return array{0: Payment, 1: bool} pembayaran dan apakah statusnya berubah
     */
    private function apply(Payment $payment, GatewayTransaction $transaction, bool $expiring = false): array
    {
        return DB::transaction(function () use ($payment, $transaction, $expiring) {
            /** @var Payment $locked */
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $current = $locked->status;
            $next = $transaction->status;

            $changes = ['gateway_status' => $transaction->rawStatus ?: $locked->gateway_status, 'last_synced_at' => now()];

            if ($next === PaymentStatus::Paid && $current !== PaymentStatus::Paid && $transaction->amount !== $locked->amount) {
                if ($current !== PaymentStatus::Failed) {
                    $changes += ['status' => PaymentStatus::Failed, 'closed_at' => now()];
                    $this->audit->record('payment.amount_mismatch', $locked, ['amount' => $locked->amount], ['gateway_amount' => $transaction->amount, 'gateway_status' => $transaction->rawStatus]);
                }
            } elseif ($next === PaymentStatus::Paid && $current !== PaymentStatus::Paid) {
                $changes += ['status' => PaymentStatus::Paid, 'paid_at' => now()];

                if ($current !== PaymentStatus::Pending) {
                    $this->audit->record('payment.late_settlement', $locked, ['status' => $current->value], ['status' => PaymentStatus::Paid->value, 'amount' => $locked->amount]);
                }
            } elseif ($current === PaymentStatus::Pending && $next !== null && $next !== PaymentStatus::Pending) {
                $status = $expiring && $next === PaymentStatus::Cancelled ? PaymentStatus::Expired : $next;
                $changes += ['status' => $status, 'closed_at' => now()];
            }

            $locked->update($changes);

            return [$locked, $locked->status !== $current];
        });
    }

    private function findReplay(User $cashier, string $idempotencyKey, int $amount): ?Payment
    {
        $payment = Payment::query()->where('user_id', $cashier->id)->where('idempotency_key', $idempotencyKey)->first();

        if ($payment !== null && $payment->amount !== $amount) {
            throw new BusinessException(ErrorCode::IdempotencyKeyReused, 'Idempotency-Key ini sudah dipakai untuk QRIS lain. Buat key baru untuk QRIS baru.', 422);
        }

        return $payment;
    }
}
