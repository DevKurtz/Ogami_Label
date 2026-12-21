<?php

namespace Tests\Feature;

use App\Http\Controllers\SubscriptionController;
use App\Models\CompanySubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesktopAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_auth_session_login_and_logout(): void
    {
        $user = User::factory()->create([
            'username' => 'desktopuser',
            'name' => 'Desktop Tester',
            'password' => 'strong-password-123',
            'terms_accepted_at' => now(),
            'terms_version' => SubscriptionController::TERMS_VERSION,
        ]);

        $this->getJson('/desktop-auth/session')
            ->assertOk()
            ->assertJsonStructure(['csrf_token', 'user'])
            ->assertJsonPath('user', null);

        $this->postJson('/desktop-auth/login', [
            'username' => 'desktopuser',
            'password' => 'wrong-password',
        ])->assertUnprocessable();

        $this->postJson('/desktop-auth/login', [
            'username' => 'DesktopUser',
            'password' => 'strong-password-123',
        ])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.username', 'desktopuser')
            ->assertJsonPath('user.name', 'Desktop Tester')
            ->assertJsonPath('user.needs_acceptance', false);

        $this->getJson('/desktop-auth/session')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id);

        $this->postJson('/desktop-auth/logout')
            ->assertOk()
            ->assertJsonPath('logged_out', true);

        $this->getJson('/desktop-auth/session')
            ->assertOk()
            ->assertJsonPath('user', null);
    }

    public function test_desktop_sync_applies_subscription_terms_and_user_name(): void
    {
        config(['services.desktop.local' => true]);
        $data = base64_encode(json_encode([
            'active_paid' => true,
            'company' => 'Ogami Client Company',
            'billing_interval' => 'yearly',
            'price_amount' => 14990,
            'monthly_limit' => 1000000,
            'starts_at' => now()->subMinute()->toIso8601String(),
            'ends_at' => now()->addYear()->toIso8601String(),
            'terms_accepted_at' => now()->toIso8601String(),
            'terms_version' => SubscriptionController::TERMS_VERSION,
            'user_name' => 'Kurt Test',
        ], JSON_THROW_ON_ERROR));

        $this->artisan('ogami:sync-desktop-subscription', ['data' => $data])->assertSuccessful();

        $company = CompanySubscription::current()->fresh();
        $this->assertTrue($company->hasActivePaidPeriod());
        $this->assertSame('yearly', $company->billing_interval);

        $localUser = User::query()->where('email', 'desktop@ogami.local')->firstOrFail();
        $this->assertSame('Kurt Test', $localUser->name);
        $this->assertSame(SubscriptionController::TERMS_VERSION, $localUser->terms_version);
        $this->assertNotNull($localUser->terms_accepted_at);
    }
}
