<?php

namespace App\Http\Controllers;

use App\Models\CompanySubscription;
use App\Models\PaymentSubmission;
use App\Services\ChatBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class MobileAdminController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        return response()->json([
            'csrf_token' => csrf_token(),
            'admin' => $request->user()?->is_admin ? $request->user()->only(['id', 'name']) : null,
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:80'],
            'password' => ['required', 'string', 'max:1024'],
        ]);
        $username = Str::lower(Str::squish($data['username']));
        $loggedIn = Auth::attemptWhen(
            ['username' => $username, 'password' => $data['password']],
            fn ($user) => (bool) $user->is_admin,
        );
        abort_unless($loggedIn, 422, 'Invalid admin credentials.');
        $request->session()->regenerate();
        return $this->session($request);
    }

    private function requireAdmin(Request $request): void
    {
        abort_unless($request->user()?->is_admin, 403, 'Admin access is required.');
    }

    public function index(Request $request, PaymentSubmissionController $payments): JsonResponse
    {
        $this->requireAdmin($request);
        $items = PaymentSubmission::query()->latest('id')->limit(100)->get([
            'id', 'user_id', 'payer_name', 'payer_email', 'reference_number', 'billing_interval', 'amount',
            'status', 'review_reason', 'reviewed_at', 'created_at',
        ]);
        $company = CompanySubscription::current();
        return response()->json([
            'submissions' => $items->map(fn ($item) => $payments->summary($item) + [
                'ends_at' => $company->manual_payment_submission_id == $item->id ? $company->ends_at : null,
            ])->values(),
            'pending_count' => PaymentSubmission::where('status', 'pending')->count(),
            'approved_total' => (int) PaymentSubmission::where('status', 'approved')->sum('amount'),
            'push_configured' => filled(config('services.firebase.service_account_base64')),
        ]);
    }

    public function proof(Request $request, PaymentSubmission $submission): JsonResponse
    {
        $this->requireAdmin($request);
        return response()->json(['mime' => $submission->proof_mime, 'base64' => $submission->proof_base64]);
    }

    public function decide(Request $request, PaymentSubmission $submission, PaymentSubmissionController $payments, ChatBroadcaster $broadcaster): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,decline'],
            'reason' => ['required_if:decision,decline', 'nullable', 'string', 'max:1000'],
        ]);
        CompanySubscription::current();
        $reviewed = DB::transaction(function () use ($request, $submission, $data) {
            $company = CompanySubscription::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $item = PaymentSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();
            abort_unless($item->status === 'pending', 409, 'This submission has already been reviewed.');
            if ($data['decision'] === 'approve') {
                abort_if($company->hasActivePaidPeriod() || ($company->paymongo_subscription_id && $company->status === 'active'), 409, 'An active subscription already exists.');
                $now = now();
                $company->forceFill([
                    'plan' => 'business',
                    'billing_interval' => $item->billing_interval,
                    'price_amount' => $item->amount,
                    'status' => 'active',
                    'monthly_upload_limit' => 1000000,
                    'starts_at' => $now,
                    'ends_at' => $item->billing_interval === 'yearly' ? $now->copy()->addYearNoOverflow() : $now->copy()->addMonthNoOverflow(),
                    'payment_verified_at' => $now,
                    'manual_payment_submission_id' => $item->id,
                    'paymongo_customer_id' => null,
                    'paymongo_subscription_id' => null,
                    'paymongo_mode' => null,
                    'cancellation_reason' => null,
                    'cancellation_details' => null,
                    'canceled_at' => null,
                    'canceled_by_user_id' => null,
                ])->save();
            }
            $item->forceFill([
                'status' => $data['decision'] === 'approve' ? 'approved' : 'declined',
                'review_reason' => $data['decision'] === 'decline' ? trim($data['reason']) : null,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => now(),
            ])->save();
            return $item;
        });
        if ($reviewed->status === 'declined' && filled($reviewed->review_reason)) {
            $this->postDeclineChatMessage($reviewed, $broadcaster);
        }
        $this->sendDecisionEmail($reviewed);
        return response()->json(['submission' => $payments->summary($reviewed)]);
    }

    private function postDeclineChatMessage(PaymentSubmission $submission, ChatBroadcaster $broadcaster): void
    {
        try {
            $amount = '₱'.number_format((int) $submission->amount);
            $body = "Payment #{$submission->id} ({$amount}) was declined.\nReason: {$submission->review_reason}\n\nIf payment was received, please expect a refund to your original account or reply here.";
            $now = now();
            $id = DB::table('client_messages')->insertGetId([
                'client_id' => $submission->user_id,
                'from_admin' => DB::raw('true'),
                'body' => $body,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $broadcaster->broadcastMessage((int) $submission->user_id, [
                'id' => (int) $id,
                'from_admin' => true,
                'body' => $body,
                'created_at' => $now->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Decline chat message could not be posted.', [
                'submission_id' => $submission->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function sendDecisionEmail(PaymentSubmission $submission): void
    {
        $mailer = (string) config('mail.default', 'log');
        if ($mailer === 'log' || $mailer === 'array' || ! filter_var($submission->payer_email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            $amount = '₱'.number_format((int) $submission->amount);
            $interval = ucfirst((string) $submission->billing_interval);
            $appUrl = (string) config('app.url');

            if ($submission->status === 'approved') {
                $endsAt = CompanySubscription::current()->ends_at?->toFormattedDateString() ?? '';
                $subject = 'Ogami Label Studio — Payment Approved';
                $body = "Hi {$submission->payer_name},\n\n"
                    ."Your {$interval} payment ({$amount}) for Ogami Label Studio has been approved.\n"
                    ."Your paid access is now active"
                    .($endsAt !== '' ? " until {$endsAt}" : '')
                    .".\n\nSign in here: {$appUrl}\n\nThank you,\nOgami Label Studio";
            } else {
                $subject = 'Ogami Label Studio — Payment Declined';
                $body = "Hi {$submission->payer_name},\n\n"
                    ."Your {$interval} payment submission ({$amount}) for Ogami Label Studio could not be approved.\n\n"
                    ."Reason: {$submission->review_reason}\n\n"
                    ."If payment was received, please expect a refund to your original account or reply to this message.\n\n"
                    ."Thank you,\nOgami Label Studio";
            }

            Mail::raw($body, function ($message) use ($submission, $subject) {
                $message->to($submission->payer_email, $submission->payer_name)->subject($subject);
            });
        } catch (Throwable $e) {
            Log::warning('Payment decision email could not be sent.', [
                'submission_id' => $submission->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function registerDevice(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate(['token' => ['required', 'string', 'max:512']]);
        DB::table('admin_push_devices')->updateOrInsert(
            ['token' => $data['token']],
            ['user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]
        );
        return response()->json(['registered' => true]);
    }

    public function removeDevice(Request $request): JsonResponse
    {
        $this->requireAdmin($request);
        $data = $request->validate(['token' => ['required', 'string', 'max:512']]);
        DB::table('admin_push_devices')->where('user_id', $request->user()->id)->where('token', $data['token'])->delete();
        return response()->json(['removed' => true]);
    }
}
