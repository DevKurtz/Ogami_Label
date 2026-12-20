<?php

namespace Tests\Feature;

use App\Http\Controllers\SubscriptionController;
use App\Models\CompanySubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymongoSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private string $subscriptionStatus = 'incomplete';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.env' => 'testing',
            'services.paymongo.mode' => 'test',
            'services.paymongo.secret_key' => 'sk_test_unit',
            'services.paymongo.public_key' => 'pk_test_unit',
            'services.paymongo.webhook_secret' => 'whsec_unit',
        ]);
        $user = User::factory()->create([
            'terms_accepted_at' => now(),
            'terms_version' => SubscriptionController::TERMS_VERSION,
        ]);
        $this->actingAs($user);
        CompanySubscription::current();

        Http::fake(function (HttpRequest $request) {
            $url = $request->url();
            $method = $request->method();

            if ($method === 'POST' && str_ends_with($url, '/subscriptions/plans')) {
                return Http::response(['data' => ['id' => 'plan_monthly_test', 'attributes' => ['amount' => 149900]]]);
            }
            if ($method === 'POST' && str_ends_with($url, '/customers')) {
                return Http::response(['data' => ['id' => 'cus_test_123']]);
            }
            if ($method === 'POST' && preg_match('~/subscriptions$~', $url)) {
                return Http::response(['data' => [
                    'id' => 'subs_test_123',
                    'attributes' => ['status' => $this->subscriptionStatus, 'latest_invoice' => ['payment_intent' => ['id' => 'pi_test_123']]],
                ]]);
            }
            if ($method === 'GET' && str_ends_with($url, '/payment_intents/pi_test_123')) {
                return Http::response(['data' => ['id' => 'pi_test_123', 'attributes' => ['client_key' => 'pi_test_123_secret_key', 'payment_method_allowed' => ['card']]]]);
            }
            if ($method === 'POST' && str_ends_with($url, '/subscriptions/subs_test_123/cancel')) {
                $this->subscriptionStatus = 'cancelled';
                return Http::response(['data' => ['id' => 'subs_test_123', 'attributes' => ['status' => 'cancelled']]]);
            }
            if ($method === 'GET' && str_ends_with($url, '/subscriptions/subs_test_123')) {
                $paid = $this->subscriptionStatus === 'active';
                return Http::response(['data' => [
                    'id' => 'subs_test_123',
                    'attributes' => [
                        'status' => $this->subscriptionStatus,
                        'livemode' => false,
                        'plan' => ['amount' => 149900],
                        'latest_invoice' => ['status' => $paid ? 'paid' : 'open'],
                        'next_billing_schedule' => now()->addMonth()->toDateString(),
                    ],
                ]]);
            }

            return Http::response(['errors' => [['detail' => 'Unexpected fake PayMongo request.']]], 500);
        });
    }

    public function test_checkout_does_not_grant_paid_access_until_provider_verifies_payment(): void
    {
        $checkout = $this->postJson('/api/subscription/checkout', ['billing_interval' => 'monthly'])
            ->assertOk()
            ->assertJsonPath('amount', 149900)
            ->assertJsonPath('subscription_id', 'subs_test_123')
            ->json();

        $this->assertFalse(CompanySubscription::current()->hasActivePaidPeriod());

        $this->subscriptionStatus = 'active';
        $this->getJson('/api/subscription/checkout/'.$checkout['attempt_id'])
            ->assertOk()
            ->assertJsonPath('status', 'active');

        $this->assertTrue(CompanySubscription::current()->fresh()->hasActivePaidPeriod());
    }

    public function test_confirmed_cancellation_immediately_removes_paid_access(): void
    {
        $company = CompanySubscription::current();
        $company->forceFill([
            'plan' => 'business', 'billing_interval' => 'monthly', 'price_amount' => 1499,
            'status' => 'active', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addMonth(),
            'paymongo_customer_id' => 'cus_test_123', 'paymongo_subscription_id' => 'subs_test_123',
            'paymongo_mode' => 'test', 'payment_verified_at' => now(), 'monthly_upload_limit' => 1000000,
        ])->save();
        $this->subscriptionStatus = 'active';

        $this->postJson('/api/subscription/cancel', ['reason' => 'unused'])
            ->assertOk()
            ->assertJsonPath('status', 'canceled')
            ->assertJsonPath('access', 'free');

        $this->assertFalse($company->fresh()->hasActivePaidPeriod());
        $this->assertSame('unused', $company->fresh()->cancellation_reason);
    }

    public function test_manual_active_status_without_paymongo_verification_never_unlocks_paid_access(): void
    {
        $company = CompanySubscription::current();
        $company->forceFill(['status' => 'active', 'ends_at' => now()->addMonth()])->save();

        $this->assertFalse($company->fresh()->hasActivePaidPeriod());
    }

    public function test_signed_past_due_webhook_revokes_access_and_duplicate_is_ignored(): void
    {
        $company = CompanySubscription::current();
        $company->forceFill([
            'plan' => 'business', 'billing_interval' => 'monthly', 'price_amount' => 1499,
            'status' => 'active', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addMonth(),
            'paymongo_customer_id' => 'cus_test_123', 'paymongo_subscription_id' => 'subs_test_123',
            'paymongo_mode' => 'test', 'payment_verified_at' => now(), 'monthly_upload_limit' => 1000000,
        ])->save();

        $timestamp = now()->timestamp;
        $raw = json_encode(['data' => [
            'id' => 'evt_test_past_due',
            'attributes' => [
                'type' => 'subscription.past_due', 'livemode' => false,
                'data' => ['id' => 'subs_test_123', 'type' => 'subscription', 'attributes' => ['id' => 'subs_test_123', 'status' => 'past_due']],
            ],
        ]], JSON_UNESCAPED_SLASHES);
        $signature = 't='.$timestamp.',te='.hash_hmac('sha256', $timestamp.'.'.$raw, 'whsec_unit').',li=';

        $this->call('POST', '/webhooks/paymongo', [], [], [], [
            'HTTP_PAYMONGO_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk()->assertJsonPath('received', true);

        $this->assertFalse($company->fresh()->hasActivePaidPeriod());
        $this->call('POST', '/webhooks/paymongo', [], [], [], [
            'HTTP_PAYMONGO_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json',
        ], $raw)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertDatabaseCount('paymongo_webhook_events', 1);
    }
}
