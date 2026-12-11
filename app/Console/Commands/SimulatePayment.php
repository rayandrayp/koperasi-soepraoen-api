<?php

namespace App\Console\Commands;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Payments\FakeGateway;
use App\Payments\PaymentGateway;
use App\Services\QrisPaymentService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:simulate {payment : ID atau order_id pembayaran} {status=paid : paid, expired, cancelled, atau failed}')]
#[Description('Mengubah status QRIS di gateway tiruan (PAYMENT_GATEWAY=fake) untuk pengembangan lokal.')]
class SimulatePayment extends Command
{
    public function handle(PaymentGateway $gateway, QrisPaymentService $payments): int
    {
        if (! $gateway instanceof FakeGateway) {
            $this->error('Perintah ini hanya untuk PAYMENT_GATEWAY=fake.');

            return self::FAILURE;
        }

        $status = PaymentStatus::tryFrom((string) $this->argument('status'));
        if ($status === null || $status === PaymentStatus::Pending) {
            $this->error('Status harus paid, expired, cancelled, atau failed.');

            return self::FAILURE;
        }

        $key = (string) $this->argument('payment');
        $payment = Payment::query()->where('order_id', $key)->orWhere('id', ctype_digit($key) ? (int) $key : 0)->first();

        if ($payment === null || $payment->provider !== $gateway->name()) {
            $this->error("Pembayaran {$key} tidak ditemukan di gateway tiruan.");

            return self::FAILURE;
        }

        $gateway->simulate($payment->order_id, $status);
        $payment = $payments->sync($payment, force: true);

        $this->info("Pembayaran {$payment->order_id} kini berstatus {$payment->status->value}.");

        return self::SUCCESS;
    }
}
