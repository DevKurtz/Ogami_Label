<?php

namespace App\Http\Controllers;

use App\Models\CompanySubscription;
use App\Models\PaymentSubmission;
use App\Services\AdminPaymentPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PaymentSubmissionController extends Controller
{
    public function latest(Request $request): JsonResponse
    {
        $submission = PaymentSubmission::query()->where('user_id', $request->user()->id)->latest('id')->first([
            'id', 'payer_name', 'payer_email', 'reference_number', 'billing_interval', 'amount', 'status',
            'review_reason', 'reviewed_at', 'created_at',
        ]);
        return response()->json(['submission' => $submission ? $this->summary($submission) : null]);
    }

    public function store(Request $request, AdminPaymentPush $push): JsonResponse
    {
        $data = $request->validate([
            'payer_name' => ['required', 'string', 'max:160'],
            'payer_email' => ['required', 'email', 'max:255'],
            'reference_number' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9\s-]+$/'],
            'billing_interval' => ['required', 'in:monthly,yearly'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        $reference = strtoupper(preg_replace('/\s+/', ' ', trim($data['reference_number'])));
        $proof = $request->file('proof');
        $encoded = base64_encode($proof->get());
        $mime = $proof->getMimeType();
        CompanySubscription::current();

        $submission = DB::transaction(function () use ($request, $data, $reference, $encoded, $mime) {
            $company = CompanySubscription::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            abort_if($company->hasActivePaidPeriod(), 409, 'The company already has an active subscription.');
            abort_if(PaymentSubmission::query()->where('status', 'pending')->exists(), 409, 'A payment is already awaiting review for this company.');
            abort_if(
                PaymentSubmission::query()->where('reference_number', $reference)->whereIn('status', ['pending', 'approved'])->exists(),
                409,
                'This reference number has already been submitted. Please double-check your receipt.'
            );
            return PaymentSubmission::create([
                'user_id' => $request->user()->id,
                'payer_name' => trim($data['payer_name']),
                'payer_email' => trim($data['payer_email']),
                'reference_number' => $reference,
                'billing_interval' => $data['billing_interval'],
                'amount' => $data['billing_interval'] === 'yearly' ? 14990 : 1499,
                'proof_mime' => $mime,
                'proof_base64' => $encoded,
                'status' => 'pending',
            ]);
        });

        $push->notifyNewSubmission();
        $this->sendPendingEmail($submission);
        return response()->json(['submission' => $this->summary($submission)], 201);
    }

    private function sendPendingEmail(PaymentSubmission $submission): void
    {
        $mailer = (string) config('mail.default', 'log');
        if ($mailer === 'log' || $mailer === 'array' || ! filter_var($submission->payer_email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            $amount = '₱'.number_format((int) $submission->amount);
            $interval = ucfirst((string) $submission->billing_interval);
            $ref = $submission->reference_number ?: 'N/A';
            $appUrl = (string) config('app.url');
            $subject = 'Ogami Label Studio — Payment Received (Pending Review)';
            $body = "Hi {$submission->payer_name},\n\n"
                ."We have received your {$interval} payment submission ({$amount}).\n"
                ."Reference No.: {$ref}\n"
                ."Submission #: {$submission->id}\n\n"
                ."Your proof of payment is now under review by the admin. You will receive another email once your access is approved or if we need any clarification.\n\n"
                ."For urgent verification, please contact Developer / Admin: Kurt Daryl DE Mesa (Alternative: PPC Head Domingo De Mesa) or send a message via Admin chat here: {$appUrl}\n\n"
                ."Thank you,\nOgami Label Studio";

            Mail::raw($body, function ($message) use ($submission, $subject) {
                $message->to($submission->payer_email, $submission->payer_name)->subject($subject);
            });
        } catch (Throwable $e) {
            Log::warning('Pending payment email could not be sent.', [
                'submission_id' => $submission->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function summary(PaymentSubmission $submission): array
    {
        return $submission->only(['id', 'payer_name', 'payer_email', 'reference_number', 'billing_interval', 'amount', 'status', 'review_reason', 'reviewed_at', 'created_at']);
    }
}
