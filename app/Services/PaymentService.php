<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentService
{
    public function __construct(private SubscriptionService $subscriptions) {}

    /**
     * Apply a DOKU status payload to an order idempotently.
     *
     * Repeated or out-of-order notifications must never grant access twice
     * or downgrade an order that has already been paid.
     *
     * @param  array<string, mixed>  $payload
     */
    public function apply(Order $order, array $payload): Order
    {
        $payload = $this->unwrap($payload);

        return DB::transaction(function () use ($order, $payload): Order {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $wasPaid = $locked->isPaid();
            $dokuStatus = $this->resolveStatus($payload);

            if ($dokuStatus === 'FAILED') {
                // DOKU Checkout lets customers retry another payment method,
                // so a failed attempt must not close the order.
                Log::info('DOKU reported a failed payment attempt; order left unchanged.', [
                    'order_id' => $locked->order_id,
                ]);

                return $locked->refresh();
            }

            $attributes = [
                'payment_type' => data_get($payload, 'channel.id')
                    ?? data_get($payload, 'service.id')
                    ?? $locked->payment_type,
                'transaction_id' => data_get($payload, 'transaction.original_request_id')
                    ?? $locked->transaction_id,
                'raw_payload' => $payload,
            ];

            $mappedStatus = $this->mapStatus($dokuStatus);

            if (! $wasPaid && $mappedStatus !== null) {
                $attributes['status'] = $mappedStatus;
            }

            if ($this->isPaidStatus($dokuStatus) && ! $wasPaid) {
                $attributes['status'] = Order::STATUS_SETTLEMENT;
                $attributes['paid_at'] = now();
            }

            $locked->update($attributes);

            if ($this->isPaidStatus($dokuStatus) && ! $wasPaid) {
                $subscription = $this->subscriptions->activate($locked->user, $locked->plan);
                $locked->update(['subscription_id' => $subscription->id]);
            }

            if (! $this->isPaidStatus($dokuStatus) && $dokuStatus !== '' && ! $wasPaid) {
                Log::info('DOKU order status updated.', [
                    'order_id' => $locked->order_id,
                    'status' => $attributes['status'] ?? $locked->status,
                ]);
            }

            return $locked->refresh();
        });
    }

    /**
     * Unwrap the response envelope used by some DOKU endpoints.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function unwrap(array $payload): array
    {
        $response = $payload['response'] ?? null;

        return is_array($response) ? $response : $payload;
    }

    /**
     * Resolve a DOKU transaction status from a notification or status response.
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveStatus(array $payload): string
    {
        $transactionStatus = strtoupper((string) data_get($payload, 'transaction.status', ''));

        if ($transactionStatus !== '') {
            return $transactionStatus;
        }

        return match (strtoupper((string) data_get($payload, 'order.status', ''))) {
            'ORDER_EXPIRED' => 'EXPIRED',
            'ORDER_GENERATED', 'ORDER_RECOVERED' => 'PENDING',
            default => '',
        };
    }

    /**
     * Determine whether a DOKU status means the order is paid.
     */
    private function isPaidStatus(string $status): bool
    {
        return $status === 'SUCCESS';
    }

    /**
     * Map a DOKU transaction status to the local order status.
     */
    private function mapStatus(string $status): ?string
    {
        return match ($status) {
            'SUCCESS' => Order::STATUS_SETTLEMENT,
            'PENDING', 'REDIRECT' => Order::STATUS_PENDING,
            'EXPIRED' => Order::STATUS_EXPIRE,
            'REFUNDED', 'PARTIAL_REFUNDED' => Order::STATUS_REFUND,
            'VOIDED', 'CANCEL' => Order::STATUS_CANCEL,
            'DENY' => Order::STATUS_DENY,
            'FAILURE' => Order::STATUS_FAILURE,
            default => null,
        };
    }
}
