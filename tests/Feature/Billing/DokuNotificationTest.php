<?php

namespace Tests\Feature\Billing;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DokuNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.doku.client_id' => 'MCH-0001-test',
            'services.doku.secret_key' => 'SK-test',
        ]);
    }

    /**
     * Test a valid SUCCESS notification activates the subscription.
     */
    public function test_valid_success_notification_activates_subscription(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $trial = Subscription::factory()->trial()->create(['user_id' => $user->id]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $order->refresh();
        $this->assertSame(Order::STATUS_SETTLEMENT, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->subscription_id);
        $this->assertSame('VIRTUAL_ACCOUNT_BCA', $order->payment_type);
        $this->assertSame('req-'.$order->id, $order->transaction_id);

        $subscription = $user->fresh()->currentSubscription();

        $this->assertNotNull($subscription);
        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->status);
        $this->assertEqualsWithDelta(
            $trial->ends_at->copy()->addDays(365)->timestamp,
            $subscription->ends_at->timestamp,
            1,
        );
        $this->assertTrue($user->fresh()->hasAppAccess());
    }

    /**
     * Test duplicated notifications never extend the subscription twice.
     */
    public function test_duplicate_notification_is_idempotent(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->trial()->create(['user_id' => $user->id]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order))->assertOk();
        $endsAt = $user->fresh()->currentSubscription()->ends_at->copy();

        $this->postNotification($this->payload($order))->assertOk();

        $this->assertSame(1, Subscription::query()->where('user_id', $user->id)->count());
        $this->assertTrue($user->fresh()->currentSubscription()->ends_at->equalTo($endsAt));
    }

    /**
     * Test notifications with an invalid signature are rejected.
     */
    public function test_invalid_signature_is_rejected(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order), signature: 'invalid-signature')
            ->assertStatus(403);

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertFalse($user->fresh()->hasAppAccess());
    }

    /**
     * Test a notification with the wrong amount is rejected.
     */
    public function test_amount_mismatch_is_rejected(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order, amount: 999))
            ->assertStatus(400);

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    /**
     * Test an expired transaction never grants access.
     */
    public function test_expired_transaction_does_not_grant_access(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order, status: 'EXPIRED'))
            ->assertOk();

        $this->assertSame(Order::STATUS_EXPIRE, $order->fresh()->status);
        $this->assertFalse($user->fresh()->hasAppAccess());
    }

    /**
     * Test a FAILED attempt leaves the order open for another payment method.
     */
    public function test_failed_attempt_does_not_close_the_order(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order, status: 'FAILED'))
            ->assertOk();

        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
        $this->assertNull($user->fresh()->currentSubscription());
    }

    /**
     * Test a renewal adds the new period after the current end date.
     */
    public function test_renewal_extends_from_the_existing_end_date(): void
    {
        $plan = Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        $current = Subscription::factory()->create([
            'user_id' => $user->id,
            'ends_at' => now()->addDays(30),
        ]);
        $order = Order::factory()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'gross_amount' => $plan->price,
        ]);

        $this->postNotification($this->payload($order))->assertOk();

        $endsAt = $user->fresh()->currentSubscription()->ends_at;

        $this->assertEqualsWithDelta(
            $current->ends_at->copy()->addDays(365)->timestamp,
            $endsAt->timestamp,
            1,
        );
    }

    /**
     * Test notifications for unknown invoices are rejected.
     */
    public function test_unknown_invoice_is_rejected(): void
    {
        $this->postNotification([
            'order' => [
                'invoice_number' => 'NQ-UNKNOWN',
                'amount' => 150000,
            ],
            'transaction' => [
                'status' => 'SUCCESS',
                'original_request_id' => 'req-unknown',
            ],
        ])->assertStatus(404);
    }

    /**
     * Send a signed DOKU notification using the exact raw JSON body.
     *
     * @param  array<string, mixed>  $payload
     */
    private function postNotification(array $payload, ?string $signature = null): TestResponse
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $clientId = (string) config('services.doku.client_id');
        $requestId = (string) Str::uuid();
        $timestamp = now()->utc()->format('Y-m-d\TH:i:s\Z');
        $digest = base64_encode(hash('sha256', $body, true));
        $component = "Client-Id:{$clientId}\n"
            ."Request-Id:{$requestId}\n"
            ."Request-Timestamp:{$timestamp}\n"
            ."Request-Target:/doku/notification\n"
            ."Digest:{$digest}";

        $signature ??= 'HMACSHA256='.base64_encode(
            hash_hmac('sha256', $component, (string) config('services.doku.secret_key'), true)
        );

        return $this->call('POST', '/doku/notification', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_CLIENT_ID' => $clientId,
            'HTTP_REQUEST_ID' => $requestId,
            'HTTP_REQUEST_TIMESTAMP' => $timestamp,
            'HTTP_SIGNATURE' => $signature,
        ], $body);
    }

    /**
     * Build a DOKU notification payload.
     *
     * @return array<string, mixed>
     */
    private function payload(Order $order, string $status = 'SUCCESS', ?int $amount = null): array
    {
        return [
            'service' => [
                'id' => 'VIRTUAL_ACCOUNT',
            ],
            'acquirer' => [
                'id' => 'BCA',
            ],
            'channel' => [
                'id' => 'VIRTUAL_ACCOUNT_BCA',
            ],
            'transaction' => [
                'status' => $status,
                'date' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                'original_request_id' => 'req-'.$order->id,
            ],
            'order' => [
                'invoice_number' => $order->order_id,
                'amount' => $amount ?? $order->gross_amount,
            ],
        ];
    }
}
