<?php

namespace App\Http\Controllers;

use App\Models\CompanySubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymongoWebhookController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $raw = $request->getContent();
        $parts = [];
        foreach (explode(',', (string) $request->header('Paymongo-Signature')) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            $parts[$key] = $value;
        }

        $timestamp = filter_var($parts['t'] ?? null, FILTER_VALIDATE_INT);
        $secret = (string) config('services.paymongo.webhook_secret');
        $signature = (string) ($parts['te'] ?? '');
        abort_unless(config('services.paymongo.mode') === 'test' && $secret !== '' && $timestamp && abs(now()->timestamp - $timestamp) <= 300, 400, 'Invalid webhook timestamp.');
        abort_unless(hash_equals(hash_hmac('sha256', $timestamp.'.'.$raw, $secret), $signature), 400, 'Invalid webhook signature.');

        $payload = json_decode($raw, true);
        $event = data_get($payload, 'data.attributes');
        $eventId = data_get($payload, 'data.id');
        $eventType = data_get($payload, 'data.attributes.type');
        abort_unless(is_array($event) && is_string($eventId) && is_string($eventType) && data_get($event, 'livemode') === false, 400, 'Invalid event payload or mode.');

        $inserted = DB::table('paymongo_webhook_events')->insertOrIgnore([
            'provider_event_id' => $eventId,
            'event_type' => $eventType,
            'mode' => 'test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if (! $inserted) return response()->json(['received' => true, 'duplicate' => true]);

        try {
            $this->applySubscriptionEvent($event, $eventType);
            DB::table('paymongo_webhook_events')->where('provider_event_id', $eventId)->update(['processed_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $exception) {
            DB::table('paymongo_webhook_events')->where('provider_event_id', $eventId)->delete();
            Log::warning('PayMongo sandbox webhook could not be applied.', ['event_id' => $eventId, 'exception' => $exception::class]);
            throw $exception;
        }

        return response()->json(['received' => true]);
    }

    private function applySubscriptionEvent(array $event, string $eventType): void
    {
        $resource = data_get($event, 'data', []);
        $attributes = data_get($resource, 'attributes', []);
        $subscriptionId = data_get($attributes, 'id') ?? data_get($attributes, 'resource_id');
        if (! is_string($subscriptionId) || (! Str::startsWith($subscriptionId, 'sub_') && ! Str::startsWith($subscriptionId, 'subs_'))) return;

        $company = CompanySubscription::query()->where('paymongo_subscription_id', $subscriptionId)->first();
        if (! $company) return;

        if (in_array($eventType, ['subscription.unpaid', 'subscription.past_due', 'subscription.invoice.payment_failed'], true)) {
            $company->forceFill(['status' => 'canceled', 'payment_verified_at' => null, 'ends_at' => now(), 'canceled_at' => now()])->save();
        } elseif (in_array($eventType, ['subscription.activated', 'subscription.updated'], true)) {
            $remote = app(\App\Services\PaymongoGateway::class)->request()->get('/subscriptions/'.$subscriptionId)->throw()->json('data');
            if (data_get($remote, 'id') === $company->paymongo_subscription_id && data_get($remote, 'attributes.livemode') === false && in_array(data_get($remote, 'attributes.status'), ['cancelled', 'incomplete_cancelled', 'unpaid', 'past_due'], true)) {
                $company->forceFill(['status' => 'canceled', 'payment_verified_at' => null, 'ends_at' => now(), 'canceled_at' => now()])->save();
            } elseif (data_get($remote, 'id') === $company->paymongo_subscription_id && data_get($remote, 'attributes.status') === 'active' && data_get($remote, 'attributes.livemode') === false) {
                // Recurring invoices are accepted only if the current invoice is confirmed paid by PayMongo.
                $invoiceStatus = data_get($remote, 'attributes.latest_invoice.status');
                if ($invoiceStatus === 'paid') $company->forceFill([
                    'status' => 'active', 'payment_verified_at' => now(),
                    'ends_at' => data_get($remote, 'attributes.next_billing_schedule')
                        ? \Illuminate\Support\Carbon::parse(data_get($remote, 'attributes.next_billing_schedule'))
                        : $company->ends_at,
                ])->save();
            }
        } elseif ($eventType === 'subscription.invoice.paid') {
            $remote = app(\App\Services\PaymongoGateway::class)->request()->get('/subscriptions/'.$subscriptionId)->throw()->json('data');
            if (data_get($remote, 'id') === $company->paymongo_subscription_id && data_get($remote, 'attributes.status') === 'active' && data_get($remote, 'attributes.livemode') === false) {
                $company->forceFill([
                    'status' => 'active', 'payment_verified_at' => now(),
                    'ends_at' => data_get($remote, 'attributes.next_billing_schedule')
                        ? \Illuminate\Support\Carbon::parse(data_get($remote, 'attributes.next_billing_schedule'))
                        : $company->ends_at,
                ])->save();
            }
        }
    }
}
