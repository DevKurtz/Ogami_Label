<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\CompanySubscription;
use App\Services\PaymongoGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SubscriptionController extends Controller
{
    public const TERMS_VERSION = 'local-draft-3';
    public const DOCUMENTS = [
        ['id' => 'terms', 'title' => 'Terms of Service'],
        ['id' => 'privacy', 'title' => 'Privacy Policy'],
        ['id' => 'cancellation', 'title' => 'Cancellation and Refund Policy'],
    ];

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = CompanySubscription::current();
        $start = now()->startOfMonth();
        $used = \App\Models\WorkbookBatch::query()->where('created_at', '>=', $start)->whereNotNull('upload_token')->distinct('upload_token')->count('upload_token');

        return response()->json([
            'company' => $company->company_name,
            'plan' => $company->plan,
            'billing_interval' => $company->billing_interval,
            'price_amount' => $company->price_amount,
            'status' => $company->status,
            'terms_accepted_at' => $user->terms_accepted_at,
            'starts_at' => $company->starts_at,
            'ends_at' => $company->ends_at,
            'monthly_limit' => $company->hasActivePaidPeriod() ? $company->monthly_upload_limit : 1,
            'labels_used' => $used,
            'files_used' => $used,
            'free_tier' => ! $company->hasActivePaidPeriod(),
            'active_paid' => $company->hasActivePaidPeriod(),
            'documents' => self::DOCUMENTS,
            'terms_version' => self::TERMS_VERSION,
            'needs_acceptance' => $user->terms_version !== self::TERMS_VERSION,
            'period_starts_at' => $start->toDateString(),
            'currency' => 'PHP',
            'billing' => $company->manual_payment_submission_id ? 'Manual payment' : ($company->paymongo_subscription_id ? 'PayMongo sandbox subscription' : 'No paid subscription'),
            'payment_source' => $company->manual_payment_submission_id ? 'manual' : ($company->paymongo_subscription_id ? 'paymongo' : null),
            'payment_configured' => app(PaymongoGateway::class)->configured(),
            'support' => config('services.ogami_support'),
            'cancellation_reason' => $company->cancellation_reason,
            'can_manage_subscription' => (bool) $user->is_admin,
        ]);
    }

    public function acceptTerms(Request $request): JsonResponse
    {
        $request->validate([
            'accepted' => ['required', 'accepted'],
            'document_versions' => ['required', 'array'],
            'document_versions.terms' => ['required', 'in:local-draft-3'],
            'document_versions.privacy' => ['required', 'in:local-draft-3'],
            'document_versions.cancellation' => ['required', 'in:local-draft-3'],
        ]);
        $request->user()->forceFill(['terms_accepted_at' => now(), 'terms_version' => self::TERMS_VERSION])->save();
        return response()->json(['accepted' => true, 'accepted_at' => $request->user()->terms_accepted_at]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $validated = $request->validate(['company_name' => ['required', 'string', 'max:160']]);
        abort_unless($request->user()->is_admin, 403);
        CompanySubscription::current()->forceFill(['company_name' => trim($validated['company_name'])])->save();
        return $this->show($request);
    }

    public function checkout(Request $request, PaymongoGateway $gateway): JsonResponse
    {
        $validated = $request->validate(['billing_interval' => ['required', 'in:monthly,yearly']]);
        abort_unless(app()->environment(['local', 'testing']), 404, 'Sandbox checkout is available only in local/test environments.');
        $gateway->assertConfigured();

        $interval = $validated['billing_interval'];
        $amount = $interval === 'yearly' ? 1499000 : 149900;
        $attemptId = (string) Str::uuid();
        $planRow = DB::table('paymongo_plans')->where('mode', 'test')->where('billing_interval', $interval)->first();
        if (! $planRow) {
            $plan = $gateway->request()->withHeaders(['Idempotency-Key' => 'ogami-test-plan-'.$interval])->post('/subscriptions/plans', ['data' => ['attributes' => [
                'name' => $interval === 'yearly' ? 'Ogami Company · Yearly' : 'Ogami Company · Monthly',
                'amount' => $amount, 'currency' => 'PHP', 'interval' => $interval,
            ]]])->throw()->json('data');
            $planId = data_get($plan, 'id');
            abort_unless(is_string($planId) && Str::startsWith($planId, 'plan_'), 502, 'Payment provider did not return a plan.');
            DB::table('paymongo_plans')->insertOrIgnore(['mode' => 'test', 'billing_interval' => $interval, 'provider_plan_id' => $planId, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
            $planRow = DB::table('paymongo_plans')->where('mode', 'test')->where('billing_interval', $interval)->first();
        }
        abort_unless((int) $planRow->amount === $amount, 409, 'The sandbox plan amount does not match the configured price.');

        CompanySubscription::current();
        DB::transaction(function () use ($request, $attemptId, $interval, $amount) {
            $company = CompanySubscription::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            abort_if($company->hasActivePaidPeriod(), 409, 'The company already has an active subscription.');
            abort_if(DB::table('paymongo_checkout_attempts')->where('user_id', $request->user()->id)->where('status', 'pending')->where('created_at', '>', now()->subMinutes(10))->exists(), 409, 'A sandbox checkout is already pending. Finish it or wait 10 minutes before retrying.');
            DB::table('paymongo_checkout_attempts')->insert([
                'id' => $attemptId, 'user_id' => $request->user()->id, 'mode' => 'test', 'billing_interval' => $interval,
                'amount' => $amount, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $nameParts = preg_split('/\s+/', trim((string) $request->user()->name), 2);
        try {
        $customer = $gateway->request()->withHeaders(['Idempotency-Key' => $attemptId.'-customer'])->post('/customers', ['data' => ['attributes' => [
            'first_name' => $nameParts[0] ?: 'Ogami', 'last_name' => $nameParts[1] ?? 'Client',
            'email' => $request->user()->email,
        ]]])->throw()->json('data');
        $customerId = data_get($customer, 'id');
        abort_unless(is_string($customerId) && Str::startsWith($customerId, 'cus_'), 502, 'Payment provider did not return a customer.');
        DB::table('paymongo_checkout_attempts')->where('id', $attemptId)->update(['provider_customer_id' => $customerId, 'updated_at' => now()]);
            $subscription = $gateway->request()->withHeaders(['Idempotency-Key' => $attemptId.'-subscription'])->post('/subscriptions', ['data' => ['attributes' => ['plan_id' => $planRow->provider_plan_id, 'customer_id' => $customerId]]])->throw()->json('data');
        } catch (\Throwable $exception) {
            DB::table('paymongo_checkout_attempts')->where('id', $attemptId)->update(['status' => 'failed', 'updated_at' => now()]);
            throw $exception;
        }
        $subscriptionId = data_get($subscription, 'id');
        $paymentIntentId = data_get($subscription, 'attributes.latest_invoice.payment_intent.id');
        abort_unless(is_string($subscriptionId) && (Str::startsWith($subscriptionId, 'sub_') || Str::startsWith($subscriptionId, 'subs_')) && is_string($paymentIntentId) && Str::startsWith($paymentIntentId, 'pi_'), 502, 'The provider did not create an initial payment intent.');
        $paymentIntent = $gateway->request()->get('/payment_intents/'.$paymentIntentId)->throw()->json('data');
        $clientKey = data_get($paymentIntent, 'attributes.client_key');
        abort_unless(is_string($clientKey) && $clientKey !== '', 502, 'The provider did not return a payment client key.');

        DB::table('paymongo_checkout_attempts')->where('id', $attemptId)->update(['provider_subscription_id' => $subscriptionId, 'payment_intent_id' => $paymentIntentId, 'updated_at' => now()]);
        return response()->json([
            'attempt_id' => $attemptId, 'subscription_id' => $subscriptionId, 'payment_intent_id' => $paymentIntentId,
            'client_key' => $clientKey, 'public_key' => $gateway->publicKey(), 'amount' => $amount,
            'billing_interval' => $interval, 'payment_method_allowed' => data_get($paymentIntent, 'attributes.payment_method_allowed', ['card']),
        ]);
    }

    public function refreshCheckout(Request $request, string $attemptId, PaymongoGateway $gateway): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $attempt = DB::table('paymongo_checkout_attempts')->where('id', $attemptId)->where('user_id', $request->user()->id)->first();
        abort_unless($attempt, 404);
        if ($attempt->status === 'verified') return response()->json(['status' => 'active']);
        $providerSubscription = $gateway->request()->get('/subscriptions/'.$attempt->provider_subscription_id)->throw()->json('data');
        $attributes = data_get($providerSubscription, 'attributes', []);
        abort_unless(data_get($providerSubscription, 'id') === $attempt->provider_subscription_id, 502);
        abort_unless((int) data_get($attributes, 'plan.amount') === (int) $attempt->amount || (int) data_get($attributes, 'amount') === (int) $attempt->amount, 409, 'Subscription amount could not be verified.');
        $invoiceStatus = data_get($attributes, 'latest_invoice.status');
        $state = data_get($attributes, 'status');
        if ($state !== 'active' || $invoiceStatus !== 'paid') return response()->json(['status' => $state === 'cancelled' || $state === 'incomplete_cancelled' ? 'failed' : 'pending'], 202);

        $interval = $attempt->billing_interval;
        $now = now();
        $endsAt = data_get($attributes, 'next_billing_schedule')
            ? \Illuminate\Support\Carbon::parse(data_get($attributes, 'next_billing_schedule'))
            : $now->copy()->add($interval === 'yearly' ? '1 year' : '1 month');
        DB::transaction(function () use ($attempt, $providerSubscription, $attributes, $interval, $now) {
            $company = CompanySubscription::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $company->forceFill([
                'plan' => 'business', 'billing_interval' => $interval, 'price_amount' => (int) $attempt->amount / 100,
                'status' => 'active', 'monthly_upload_limit' => 1000000, 'starts_at' => $now,
                'ends_at' => data_get($attributes, 'next_billing_schedule')
                    ? \Illuminate\Support\Carbon::parse(data_get($attributes, 'next_billing_schedule'))
                    : $now->copy()->add($interval === 'yearly' ? '1 year' : '1 month'),
                'paymongo_customer_id' => $attempt->provider_customer_id,
                'paymongo_subscription_id' => data_get($providerSubscription, 'id'), 'paymongo_mode' => 'test',
                'manual_payment_submission_id' => null,
                'payment_verified_at' => $now, 'cancellation_reason' => null, 'cancellation_details' => null, 'canceled_at' => null,
            ])->save();
            DB::table('paymongo_checkout_attempts')->where('id', $attempt->id)->update(['status' => 'verified', 'verified_at' => $now, 'updated_at' => $now]);
        });
        return response()->json(['status' => 'active', 'ends_at' => $endsAt->toIso8601String()]);
    }

    public function cancel(Request $request, PaymongoGateway $gateway): JsonResponse
    {
        abort_unless(app()->environment(['local', 'testing']), 404);
        $validated = $request->validate([
            'reason' => ['required', 'in:too_expensive,missing_features,switched_service,unused,technical_issue,other'],
            'details' => ['required_if:reason,other,technical_issue', 'nullable', 'string', 'min:10', 'max:1000'],
        ]);
        $company = CompanySubscription::current();
        abort_unless($company->hasActivePaidPeriod() && $company->paymongo_subscription_id && ! $company->manual_payment_submission_id, 409, 'There is no active PayMongo subscription to cancel.');

        $reasonForPaymongo = $validated['reason'] === 'technical_issue' ? 'other' : $validated['reason'];
        try {
            $gateway->request()->withHeaders(['Idempotency-Key' => 'ogami-cancel-'.$company->paymongo_subscription_id])
                ->post('/subscriptions/'.$company->paymongo_subscription_id.'/cancel', ['data' => ['attributes' => ['cancellation_reason' => $reasonForPaymongo]]])
                ->throw();
        } catch (\Throwable) {
            // A timeout may occur after PayMongo canceled it, so always check provider state before deciding access.
        }
        $remote = $gateway->request()->get('/subscriptions/'.$company->paymongo_subscription_id)->throw()->json('data');
        abort_unless(data_get($remote, 'id') === $company->paymongo_subscription_id && data_get($remote, 'attributes.status') === 'cancelled', 502, 'PayMongo has not confirmed cancellation. Access remains unchanged; try again or contact support.');

        $company->forceFill([
            'status' => 'canceled', 'payment_verified_at' => null, 'ends_at' => now(), 'canceled_at' => now(),
            'cancellation_reason' => $validated['reason'], 'cancellation_details' => $validated['details'] ?? null,
            'canceled_by_user_id' => $request->user()->id,
        ])->save();
        return response()->json(['status' => 'canceled', 'access' => 'free', 'message' => 'Cancellation confirmed. Paid access has ended; Free allows one workbook file this month.']);
    }

    public function assertCanGenerate(Request $request, int $requested): void
    {
        $user = $request->user();
        if (! $user->terms_accepted_at || $user->terms_version !== self::TERMS_VERSION) {
            throw ValidationException::withMessages(['subscription' => 'Review and accept the current Terms, Privacy Policy, and Cancellation Policy before uploading.']);
        }
        $company = CompanySubscription::current();
        $limit = $company->hasActivePaidPeriod() ? $company->monthly_upload_limit : 1;
        $used = \App\Models\WorkbookBatch::query()->where('created_at', '>=', now()->startOfMonth())->whereNotNull('upload_token')->distinct('upload_token')->count('upload_token');
        if ($used + 1 > $limit) {
            throw ValidationException::withMessages(['subscription' => "Monthly workbook upload limit reached ({$used}/{$limit})."]);
        }
    }

}
