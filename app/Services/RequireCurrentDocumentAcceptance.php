<?php

namespace App\Services;

use App\Http\Controllers\SubscriptionController;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCurrentDocumentAcceptance
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user || ! $user->terms_accepted_at || $user->terms_version !== SubscriptionController::TERMS_VERSION) {
            return response()->json(['message' => 'Accept the current Terms of Service, Privacy Policy, and Cancellation and Refund Policy before continuing.'], 403);
        }

        return $next($request);
    }
}
