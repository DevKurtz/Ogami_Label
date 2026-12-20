<?php

namespace App\Http\Controllers;

use App\Models\CompanySubscription;
use App\Models\PaymentSubmission;
use App\Services\AdminPaymentPush;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentSubmissionController extends Controller
{
    public function latest(Request $request): JsonResponse
    {
        $submission = PaymentSubmission::query()->where('user_id', $request->user()->id)->latest('id')->first([
            'id', 'payer_name', 'payer_email', 'billing_interval', 'amount', 'status',
            'review_reason', 'reviewed_at', 'created_at',
        ]);
        return response()->json(['submission' => $submission ? $this->summary($submission) : null]);
    }

    public function store(Request $request, AdminPaymentPush $push): JsonResponse
    {
        $data = $request->validate([
            'payer_name' => ['required', 'string', 'max:160'],
            'payer_email' => ['required', 'email', 'max:255'],
            'billing_interval' => ['required', 'in:monthly,yearly'],
            'proof' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        $proof = $request->file('proof');
        $encoded = base64_encode($proof->get());
        $mime = $proof->getMimeType();
        CompanySubscription::current();

        $submission = DB::transaction(function () use ($request, $data, $encoded, $mime) {
            $company = CompanySubscription::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            abort_if($company->hasActivePaidPeriod(), 409, 'The company already has an active subscription.');
            abort_if(PaymentSubmission::query()->where('status', 'pending')->exists(), 409, 'A payment is already awaiting review for this company.');
            return PaymentSubmission::create([
                'user_id' => $request->user()->id,
                'payer_name' => trim($data['payer_name']),
                'payer_email' => trim($data['payer_email']),
                'billing_interval' => $data['billing_interval'],
                'amount' => $data['billing_interval'] === 'yearly' ? 14990 : 1499,
                'proof_mime' => $mime,
                'proof_base64' => $encoded,
                'status' => 'pending',
            ]);
        });

        $push->notifyNewSubmission();
        return response()->json(['submission' => $this->summary($submission)], 201);
    }

    public function summary(PaymentSubmission $submission): array
    {
        return $submission->only(['id', 'payer_name', 'payer_email', 'billing_interval', 'amount', 'status', 'review_reason', 'reviewed_at', 'created_at']);
    }
}
