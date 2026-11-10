<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Doku\DokuClient;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class DokuNotificationController extends Controller
{
    /**
     * Handle an HTTP notification sent by DOKU.
     */
    public function __invoke(
        Request $request,
        DokuClient $client,
        PaymentService $payments,
    ): JsonResponse {
        if (! $client->verifyNotification($request)) {
            Log::warning('Notifikasi DOKU dengan signature tidak valid.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($request->getContent(), true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $invoiceNumber = (string) data_get($payload, 'order.invoice_number', '');

        $order = Order::query()
            ->where('order_id', $invoiceNumber)
            ->first();

        if ($order === null) {
            Log::warning('Notifikasi DOKU untuk order yang tidak dikenal.', [
                'invoice_number' => $invoiceNumber,
            ]);

            return response()->json(['message' => 'Order not found.'], 404);
        }

        $grossAmount = (int) round((float) data_get($payload, 'order.amount', 0));

        if ($grossAmount !== $order->gross_amount) {
            Log::error('Nominal notifikasi DOKU tidak cocok.', [
                'order_id' => $order->order_id,
                'expected' => $order->gross_amount,
                'received' => $grossAmount,
            ]);

            return response()->json(['message' => 'Amount mismatch.'], 400);
        }

        $payments->apply($order, $payload);

        return response()->json(['ok' => true]);
    }
}
