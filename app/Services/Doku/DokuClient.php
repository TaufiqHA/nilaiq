<?php

namespace App\Services\Doku;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class DokuClient
{
    private const CHECKOUT_TARGET = '/checkout/v1/payment';

    /**
     * Create a DOKU Checkout payment and return its token and payment URL.
     *
     * @return array{token: string, redirect_url: string, expires_at: CarbonImmutable|null}
     */
    public function createPayment(Order $order, User $user, ?Plan $plan = null): array
    {
        $plan ??= $order->plan;

        $payload = [
            'order' => [
                'invoice_number' => $order->order_id,
                'amount' => $order->gross_amount,
                'currency' => 'IDR',
                'callback_url' => route('billing.finish', ['order_id' => $order->order_id]),
                'callback_url_result' => route('billing.finish', ['order_id' => $order->order_id]),
                'auto_redirect' => true,
                'line_items' => [[
                    'id' => $plan?->code ?? Plan::ANNUAL_CODE,
                    'name' => Str::limit($plan?->name ?? 'Langganan NilaiQ', 255, ''),
                    'quantity' => 1,
                    'price' => $order->gross_amount,
                ]],
            ],
            'payment' => [
                'payment_due_date' => (int) config('services.doku.payment_due_date', 1440),
            ],
            'customer' => [
                'id' => (string) $user->id,
                'name' => Str::limit($user->name, 255, ''),
                'email' => $user->email,
            ],
            'additional_info' => [
                'override_notification_url' => route('doku.notification'),
            ],
        ];

        $body = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $response = $this->request()
            ->withHeaders($this->signatureHeaders(self::CHECKOUT_TARGET, $body))
            ->withBody($body, 'application/json')
            ->post(self::CHECKOUT_TARGET)
            ->throw();

        /** @var array<string, mixed> $data */
        $data = $response->json();

        $token = (string) data_get($data, 'response.payment.token_id', '');
        $redirectUrl = (string) data_get($data, 'response.payment.url', '');

        if ($token === '' || $redirectUrl === '') {
            throw new RuntimeException('DOKU tidak mengembalikan URL pembayaran.');
        }

        return [
            'token' => $token,
            'redirect_url' => $redirectUrl,
            'expires_at' => $this->parseExpiredDate(data_get($data, 'response.payment.expired_date')),
        ];
    }

    /**
     * Fetch the latest transaction status from DOKU by invoice number.
     *
     * @return array<string, mixed>
     */
    public function getTransactionStatus(string $invoiceNumber): array
    {
        $target = '/orders/v1/status/'.rawurlencode($invoiceNumber);

        $response = $this->request()
            ->withHeaders($this->signatureHeaders($target))
            ->get($target)
            ->throw();

        /** @var array<string, mixed> $data */
        $data = $response->json();

        return $data;
    }

    /**
     * Verify the signature of an HTTP notification sent by DOKU.
     */
    public function verifyNotification(Request $request): bool
    {
        $clientId = (string) config('services.doku.client_id');
        $secretKey = (string) config('services.doku.secret_key');

        if ($clientId === '' || $secretKey === '') {
            return false;
        }

        $requestClientId = (string) $request->header('Client-Id');
        $requestId = (string) $request->header('Request-Id');
        $timestamp = (string) $request->header('Request-Timestamp');
        $signature = (string) $request->header('Signature');

        if ($requestClientId === '' || $requestId === '' || $timestamp === '' || $signature === '') {
            return false;
        }

        if (! hash_equals($clientId, $requestClientId)) {
            return false;
        }

        $digest = base64_encode(hash('sha256', $request->getContent(), true));
        $component = $this->signatureComponent(
            $clientId,
            $requestId,
            $timestamp,
            '/'.ltrim($request->path(), '/'),
            $digest,
        );
        $expected = 'HMACSHA256='.base64_encode(hash_hmac('sha256', $component, $secretKey, true));

        return hash_equals($expected, $signature);
    }

    /**
     * Determine whether DOKU credentials are configured.
     */
    public function isConfigured(): bool
    {
        return (string) config('services.doku.client_id') !== ''
            && (string) config('services.doku.secret_key') !== '';
    }

    /**
     * Build the headers required to sign a DOKU API request.
     *
     * @return array<string, string>
     */
    private function signatureHeaders(string $target, string $body = ''): array
    {
        $clientId = (string) config('services.doku.client_id');
        $secretKey = (string) config('services.doku.secret_key');

        if ($clientId === '' || $secretKey === '') {
            throw new RuntimeException('Kredensial DOKU belum dikonfigurasi.');
        }

        $requestId = (string) Str::uuid();
        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $digest = $body === '' ? '' : base64_encode(hash('sha256', $body, true));
        $component = $this->signatureComponent($clientId, $requestId, $timestamp, $target, $digest);

        return [
            'Client-Id' => $clientId,
            'Request-Id' => $requestId,
            'Request-Timestamp' => $timestamp,
            'Signature' => 'HMACSHA256='.base64_encode(hash_hmac('sha256', $component, $secretKey, true)),
        ];
    }

    /**
     * Build the signature component string defined by DOKU.
     */
    private function signatureComponent(
        string $clientId,
        string $requestId,
        string $timestamp,
        string $target,
        string $digest,
    ): string {
        $component = 'Client-Id:'.$clientId."\n"
            .'Request-Id:'.$requestId."\n"
            .'Request-Timestamp:'.$timestamp."\n"
            .'Request-Target:'.$target;

        if ($digest !== '') {
            $component .= "\nDigest:".$digest;
        }

        return $component;
    }

    /**
     * Build an authenticated request to the DOKU API.
     */
    private function request(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Kredensial DOKU belum dikonfigurasi.');
        }

        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->timeout(15)
            ->connectTimeout(5)
            ->retry(2, 200);
    }

    /**
     * Get the API base URL for the active environment.
     */
    private function baseUrl(): string
    {
        return config('services.doku.is_production')
            ? 'https://api.doku.com'
            : 'https://api-sandbox.doku.com';
    }

    /**
     * Parse the DOKU expiry timestamp (UTC+7) into an immutable datetime.
     */
    private function parseExpiredDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $expiresAt = CarbonImmutable::createFromFormat('YmdHis', $value, 'Asia/Jakarta');

            return $expiresAt instanceof CarbonImmutable ? $expiresAt->utc() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
