<?php

namespace App\Http\Controllers;

use App\Services\QrisPaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Notifikasi pembayaran dari payment gateway.
 */
class PaymentWebhookController extends Controller
{
    public function __construct(private readonly QrisPaymentService $payments) {}

    /**
     * Notifikasi Midtrans
     *
     * Dipanggil Midtrans, bukan frontend. Signature diperiksa (`WEBHOOK_SIGNATURE_INVALID`, 403), lalu status
     * dikonfirmasi langsung ke Midtrans sebelum pembayaran ditandai lunas. Notifikasi ganda aman.
     * `PAYMENT_GATEWAY_ERROR` (502) bila konfirmasi gagal, agar Midtrans mengirim ulang.
     *
     * @unauthenticated
     */
    public function midtrans(Request $request): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $this->payments->handleNotification($payload, $request->ip());

        return response()->json(['message' => 'OK']);
    }
}
