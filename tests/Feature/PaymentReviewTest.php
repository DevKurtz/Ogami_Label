<?php

namespace Tests\Feature;

use App\Models\CompanySubscription;
use App\Models\PaymentSubmission;
use App\Models\User;
use App\Services\AdminPaymentPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PaymentReviewTest extends TestCase
{
    use RefreshDatabase;

    private function receipt(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('receipt.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aZkAAAAASUVORK5CYII='
        ));
    }

    private function submit(User $user, string $interval = 'monthly', string $ref = '123456789012'): array
    {
        $this->mock(AdminPaymentPush::class)->shouldReceive('notifyNewSubmission')->once();
        return $this->actingAs($user)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/payment-submissions', [
                'payer_name' => 'Test Payer',
                'payer_email' => 'payer@example.com',
                'reference_number' => $ref,
                'billing_interval' => $interval,
                'proof' => $this->receipt(),
            ])->assertCreated()->json('submission');
    }

    public function test_submission_can_be_reviewed_and_activates_shared_access(): void
    {
        $client = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $submission = $this->submit($client, 'yearly');
        $this->assertSame(14990, $submission['amount']);
        $this->assertFalse(CompanySubscription::current()->hasActivePaidPeriod());

        $this->actingAs($client)->getJson('/admin-mobile/payments')->assertForbidden();
        $this->getJson('/admin-mobile/payments/'.$submission['id'].'/proof')->assertForbidden();
        $this->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', ['decision' => 'approve'])->assertForbidden();

        $this->actingAs($admin)->getJson('/admin-mobile/payments')
            ->assertOk()->assertJsonPath('pending_count', 1);
        $this->getJson('/admin-mobile/payments/'.$submission['id'].'/proof')
            ->assertOk()->assertJsonPath('mime', 'image/png');
        $this->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('submission.status', 'approved');
        $this->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', ['decision' => 'approve'])
            ->assertConflict();
        $company = CompanySubscription::current()->fresh();
        $this->assertTrue($company->hasActivePaidPeriod());
        $this->assertSame('yearly', $company->billing_interval);
        $this->assertSame((int) $submission['id'], (int) $company->manual_payment_submission_id);

        $this->actingAs($client)->getJson('/api/payment-submissions/latest')
            ->assertOk()->assertJsonPath('submission.status', 'approved');
        $this->getJson('/api/subscription')->assertOk()->assertJsonPath('active_paid', true);
    }

    public function test_decline_requires_a_reason_and_does_not_activate_access(): void
    {
        $client = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $submission = $this->submit($client);
        $this->actingAs($admin)->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', ['decision' => 'decline'])
            ->assertUnprocessable();
        $this->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', [
            'decision' => 'decline', 'reason' => 'Receipt is unreadable.',
        ])->assertOk()->assertJsonPath('submission.status', 'declined');
        $this->assertFalse(CompanySubscription::current()->hasActivePaidPeriod());
        $this->actingAs($client)->getJson('/api/payment-submissions/latest')
            ->assertJsonPath('submission.review_reason', 'Receipt is unreadable.');
        $this->actingAs(User::factory()->create())->getJson('/api/payment-submissions/latest')
            ->assertJsonPath('submission', null);
    }

    public function test_a_second_pending_submission_is_rejected(): void
    {
        $client = User::factory()->create();
        $this->submit($client);
        $this->actingAs($client)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/payment-submissions', [
                'payer_name' => 'Test Payer', 'payer_email' => 'payer@example.com',
                'reference_number' => '999999999999',
                'billing_interval' => 'monthly', 'proof' => $this->receipt(),
            ])->assertConflict();
        $this->assertSame(1, PaymentSubmission::count());
    }

    public function test_a_duplicate_approved_reference_number_is_rejected(): void
    {
        $client = User::factory()->create();
        $admin = User::factory()->create(['is_admin' => true]);
        $submission = $this->submit($client, 'monthly', 'REF-77889900');
        $this->actingAs($admin)->postJson('/admin-mobile/payments/'.$submission['id'].'/decision', ['decision' => 'approve'])
            ->assertOk();
        CompanySubscription::current()->forceFill(['ends_at' => now()->subDay()])->save();

        $this->actingAs($client)->withHeaders(['Accept' => 'application/json'])
            ->post('/api/payment-submissions', [
                'payer_name' => 'Test Payer', 'payer_email' => 'payer@example.com',
                'reference_number' => 'ref-77889900',
                'billing_interval' => 'monthly', 'proof' => $this->receipt(),
            ])->assertConflict();
    }

    public function test_mobile_sign_in_requires_an_admin_account(): void
    {
        User::factory()->create(['username' => 'client', 'password' => 'test-password']);
        User::factory()->create(['username' => 'admin', 'password' => 'test-password', 'is_admin' => true]);
        $this->postJson('/admin-mobile/login', ['username' => 'client', 'password' => 'test-password'])
            ->assertUnprocessable();
        $this->postJson('/admin-mobile/login', ['username' => 'admin', 'password' => 'test-password'])
            ->assertOk()->assertJsonPath('admin.name', User::where('username', 'admin')->first()->name);
        $this->getJson('/admin-mobile/session')->assertOk()->assertJsonStructure(['csrf_token', 'admin' => ['id', 'name']]);
    }

    public function test_desktop_sync_only_applies_in_the_local_desktop_workspace(): void
    {
        $data = base64_encode(json_encode([
            'active_paid' => true, 'company' => 'Ogami Client Company',
            'billing_interval' => 'monthly', 'price_amount' => 1499, 'monthly_limit' => 1000000,
            'starts_at' => now()->subMinute()->toIso8601String(),
            'ends_at' => now()->addMonth()->toIso8601String(),
        ], JSON_THROW_ON_ERROR));
        config(['services.desktop.local' => false]);
        $this->artisan('ogami:sync-desktop-subscription', ['data' => $data])->assertFailed();
        config(['services.desktop.local' => true]);
        $this->artisan('ogami:sync-desktop-subscription', ['data' => $data])->assertSuccessful();
        $this->assertTrue(CompanySubscription::current()->hasActivePaidPeriod());
    }
}
