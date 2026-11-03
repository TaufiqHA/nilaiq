<?php

namespace Tests\Feature\Billing;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DokuCheckoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.doku.client_id' => 'MCH-0001-test',
            'services.doku.secret_key' => 'SK-test',
            'services.doku.is_production' => false,
            'services.doku.payment_due_date' => 1440,
        ]);
    }

    /**
     * Test the billing page shows trial information.
     */
    public function test_trial_user_can_view_billing_page(): void
    {
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->trial()->create(['user_id' => $user->id]);
        Plan::factory()->create();

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Trial')
            ->assertSee('Bayar & Aktifkan Langganan')
            ->assertSee('Riwayat Transaksi');
    }

    /**
     * Test the renewal button is hidden before the five day window.
     */
    public function test_billing_page_hides_renewal_before_the_window(): void
    {
        Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->create([
            'user_id' => $user->id,
            'status' => Subscription::STATUS_ACTIVE,
            'ends_at' => now()->addDays(10),
        ]);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertDontSee('Perpanjang 1 Tahun')
            ->assertDontSee('Perpanjangan belum dibuka')
            ->assertDontSee('Pembayaran diproses aman oleh DOKU');
    }

    /**
     * Test the renewal button appears inside the five day window.
     */
    public function test_billing_page_shows_renewal_inside_the_window(): void
    {
        Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->create([
            'user_id' => $user->id,
            'status' => Subscription::STATUS_ACTIVE,
            'ends_at' => now()->addDays(5),
        ]);

        $this->actingAs($user)
            ->get(route('billing.index'))
            ->assertOk()
            ->assertSee('Perpanjang 1 Tahun');
    }

    /**
     * Test early renewal is rejected by the backend.
     */
    public function test_checkout_rejects_early_renewal(): void
    {
        Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->create([
            'user_id' => $user->id,
            'status' => Subscription::STATUS_ACTIVE,
            'ends_at' => now()->addDays(10),
        ]);

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Perpanjangan dapat dilakukan mulai 5 hari sebelum masa aktif berakhir.');

        $this->assertSame(0, Order::query()->count());
    }

    /**
     * Test renewal is allowed inside the five day window.
     */
    public function test_checkout_allows_renewal_inside_the_window(): void
    {
        Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();
        Subscription::factory()->create([
            'user_id' => $user->id,
            'status' => Subscription::STATUS_ACTIVE,
            'ends_at' => now()->addDays(5),
        ]);

        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response($this->paymentResponse('renewal-token')),
        ]);

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertOk()
            ->assertJsonPath('token', 'renewal-token');

        $this->assertSame(1, Order::query()->count());
    }

    /**
     * Test lifetime accounts cannot start a checkout.
     */
    public function test_lifetime_account_cannot_checkout(): void
    {
        Plan::factory()->create();
        /** @var User $user */
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Akun Anda memiliki akses selamanya. Tidak ada pembayaran yang diperlukan.');

        $this->assertSame(0, Order::query()->count());
    }

    /**
     * Test checkout creates a pending order and redirects to DOKU.
     */
    public function test_checkout_creates_order_and_redirects_to_doku(): void
    {
        $plan = Plan::factory()->create();
        $redirectUrl = 'https://sandbox.doku.com/checkout/v1/payment/snap-token-123';

        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response($this->paymentResponse('snap-token-123', $redirectUrl)),
        ]);

        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();

        $this->actingAs($user)
            ->post(route('billing.checkout'))
            ->assertRedirect($redirectUrl);

        $order = Order::query()->firstOrFail();

        $this->assertSame($user->id, $order->user_id);
        $this->assertSame($plan->id, $order->plan_id);
        $this->assertSame($plan->price, $order->gross_amount);
        $this->assertSame(Order::STATUS_PENDING, $order->status);
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{1,30}$/', $order->order_id);
        $this->assertSame('snap-token-123', $order->payment_token);
        $this->assertSame($redirectUrl, $order->payment_url);
        $this->assertNotNull($order->expires_at);

        Http::assertSent(function (Request $request) use ($plan, $order): bool {
            $data = $request->data();
            $timestamp = $request->header('Request-Timestamp')[0];
            $requestId = $request->header('Request-Id')[0];
            $digest = base64_encode(hash('sha256', $request->body(), true));
            $component = "Client-Id:MCH-0001-test\n"
                ."Request-Id:{$requestId}\n"
                ."Request-Timestamp:{$timestamp}\n"
                ."Request-Target:/checkout/v1/payment\n"
                ."Digest:{$digest}";

            return $request->url() === 'https://api-sandbox.doku.com/checkout/v1/payment'
                && $request->hasHeader('Client-Id', 'MCH-0001-test')
                && $request->hasHeader('Request-Id')
                && $request->hasHeader('Request-Timestamp')
                && $request->header('Signature')[0] === 'HMACSHA256='.base64_encode(
                    hash_hmac('sha256', $component, 'SK-test', true)
                )
                && $data['order']['invoice_number'] === $order->order_id
                && $data['order']['amount'] === $plan->price
                && $data['payment']['payment_due_date'] === 1440
                && $data['customer']['email'] === $order->user->email;
        });
    }

    /**
     * Test an existing pending order is reused instead of duplicated.
     */
    public function test_checkout_reuses_pending_order(): void
    {
        Plan::factory()->create();

        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response($this->paymentResponse('snap-token-123')),
        ]);

        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();

        $this->actingAs($user)->post(route('billing.checkout'));
        $this->actingAs($user)->post(route('billing.checkout'));

        $this->assertSame(1, Order::query()->count());
        Http::assertSentCount(1);
    }

    /**
     * Test checkout returns JSON with the payment URL when requested.
     */
    public function test_checkout_returns_json_for_ajax_requests(): void
    {
        Plan::factory()->create();
        $redirectUrl = 'https://sandbox.doku.com/checkout/v1/payment/snap-token-ajax';

        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response($this->paymentResponse('snap-token-ajax', $redirectUrl)),
        ]);

        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertOk()
            ->assertJson([
                'token' => 'snap-token-ajax',
                'redirect_url' => $redirectUrl,
            ]);
    }

    /**
     * Test a DOKU failure is reported and the order is marked failed.
     */
    public function test_checkout_handles_doku_failure(): void
    {
        Plan::factory()->create();

        Http::fake([
            'api-sandbox.doku.com/checkout/v1/payment' => Http::response([
                'message' => ['Internal error'],
            ], 500),
        ]);

        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Gagal membuat transaksi pembayaran. Silakan coba lagi.');

        $this->assertSame(Order::STATUS_FAILURE, Order::query()->firstOrFail()->status);
    }

    /**
     * Test checkout refuses to run without DOKU credentials.
     */
    public function test_checkout_requires_doku_configuration(): void
    {
        Plan::factory()->create();
        config(['services.doku.client_id' => '']);

        /** @var User $user */
        $user = User::factory()->withoutSubscription()->create();

        $this->actingAs($user)
            ->postJson(route('billing.checkout'))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pembayaran belum dikonfigurasi. Silakan hubungi admin.');

        $this->assertSame(0, Order::query()->count());
    }

    /**
     * Build a successful DOKU Checkout response.
     *
     * @return array<string, mixed>
     */
    private function paymentResponse(string $token, ?string $url = null): array
    {
        return [
            'message' => ['SUCCESS'],
            'response' => [
                'payment' => [
                    'token_id' => $token,
                    'url' => $url ?? 'https://sandbox.doku.com/checkout/v1/payment/'.$token,
                    'expired_date' => now('Asia/Jakarta')->addDay()->format('YmdHis'),
                ],
            ],
        ];
    }
}
