<?php

namespace Tests\Feature\Billing;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Doku\DokuClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DokuStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.doku.client_id' => 'MCH-0001-test',
            'services.doku.secret_key' => 'SK-test',
            'services.doku.is_production' => false,
        ]);
    }

    /**
     * Test the sync action uses the DOKU API host and activates access.
     */
    public function test_manual_sync_uses_the_api_host_and_activates_subscription(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'payment_token' => 'doku-token',
            'gross_amount' => $plan->price,
        ]);

        Http::fake([
            'api-sandbox.doku.com/orders/v1/status/*' => Http::response($this->successPayload($order)),
        ]);

        $this->actingAs($user)
            ->post(route('billing.sync'))
            ->assertRedirect(route('billing.index'));

        $order->refresh();

        $this->assertSame(Order::STATUS_SETTLEMENT, $order->status);
        $this->assertSame(Subscription::STATUS_ACTIVE, $user->fresh()->currentSubscription()?->status);

        Http::assertSent(function (Request $request) use ($order): bool {
            $timestamp = $request->header('Request-Timestamp')[0];
            $requestId = $request->header('Request-Id')[0];
            $component = "Client-Id:MCH-0001-test\n"
                ."Request-Id:{$requestId}\n"
                ."Request-Timestamp:{$timestamp}\n"
                ."Request-Target:/orders/v1/status/{$order->order_id}";

            return $request->url() === 'https://api-sandbox.doku.com/orders/v1/status/'.$order->order_id
                && $request->hasHeader('Client-Id', 'MCH-0001-test')
                && $request->header('Signature')[0] === 'HMACSHA256='.base64_encode(
                    hash_hmac('sha256', $component, 'SK-test', true)
                );
        });
    }

    /**
     * Test the reconciliation command settles pending orders.
     */
    public function test_command_settles_pending_orders(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'payment_token' => 'doku-token',
            'gross_amount' => $plan->price,
        ]);

        Http::fake([
            'api-sandbox.doku.com/orders/v1/status/*' => Http::response($this->successPayload($order)),
        ]);

        $this->artisan('orders:sync-pending')->assertSuccessful();

        $this->assertSame(Order::STATUS_SETTLEMENT, $order->fresh()->status);
        $this->assertSame(Subscription::STATUS_ACTIVE, $user->fresh()->currentSubscription()?->status);
    }

    /**
     * Test a mismatched amount is never treated as paid.
     */
    public function test_command_rejects_amount_mismatch(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'payment_token' => 'doku-token',
            'gross_amount' => $plan->price,
        ]);

        Http::fake([
            'api-sandbox.doku.com/orders/v1/status/*' => Http::response([
                ...$this->successPayload($order),
                'order' => [
                    'invoice_number' => $order->order_id,
                    'amount' => 999,
                    'status' => 'ORDER_GENERATED',
                ],
            ]),
        ]);

        $this->artisan('orders:sync-pending')->assertSuccessful();

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertNull($user->fresh()->currentSubscription());
    }

    /**
     * Test an expired order status is applied without granting access.
     */
    public function test_expired_order_status_marks_the_order_expired(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'payment_token' => 'doku-token',
            'gross_amount' => $plan->price,
        ]);

        Http::fake([
            'api-sandbox.doku.com/orders/v1/status/*' => Http::response([
                'order' => [
                    'invoice_number' => $order->order_id,
                    'amount' => $order->gross_amount,
                    'status' => 'ORDER_EXPIRED',
                ],
            ]),
        ]);

        $this->artisan('orders:sync-pending')->assertSuccessful();

        $this->assertSame(Order::STATUS_EXPIRE, $order->fresh()->status);
        $this->assertFalse($user->fresh()->hasAppAccess());
    }

    /**
     * Test production status requests use the production API host.
     */
    public function test_production_status_uses_the_production_api_host(): void
    {
        config(['services.doku.is_production' => true]);

        Http::fake([
            'api.doku.com/orders/v1/status/ORDER-123' => Http::response([
                'order' => [
                    'invoice_number' => 'ORDER-123',
                    'amount' => 150000,
                    'status' => 'ORDER_GENERATED',
                ],
            ]),
        ]);

        app(DokuClient::class)->getTransactionStatus('ORDER-123');

        Http::assertSent(
            fn (Request $request): bool => $request->url() === 'https://api.doku.com/orders/v1/status/ORDER-123'
        );
    }

    /**
     * Build a successful DOKU status payload.
     *
     * @return array<string, mixed>
     */
    private function successPayload(Order $order): array
    {
        return [
            'order' => [
                'invoice_number' => $order->order_id,
                'amount' => $order->gross_amount,
                'status' => 'ORDER_GENERATED',
            ],
            'transaction' => [
                'status' => 'SUCCESS',
                'date' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'original_request_id' => 'trx-'.$order->id,
            ],
            'service' => [
                'id' => 'VIRTUAL_ACCOUNT',
            ],
            'channel' => [
                'id' => 'VIRTUAL_ACCOUNT_BCA',
            ],
        ];
    }
}
