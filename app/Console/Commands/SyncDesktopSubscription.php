<?php

namespace App\Console\Commands;

use App\Models\CompanySubscription;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class SyncDesktopSubscription extends Command
{
    protected $signature = 'ogami:sync-desktop-subscription {data : Base64 encoded portal response}';
    protected $description = 'Apply the online portal subscription to the local desktop workspace';

    public function handle(): int
    {
        if (! config('services.desktop.local')) {
            return self::FAILURE;
        }
        $decoded = base64_decode((string) $this->argument('data'), true);
        $data = is_string($decoded) ? json_decode($decoded, true) : null;
        if (! is_array($data)) {
            return self::FAILURE;
        }
        $validator = Validator::make($data, [
            'active_paid' => ['required', 'boolean'],
            'company' => ['required', 'string', 'max:160'],
            'billing_interval' => ['required', 'in:monthly,yearly'],
            'price_amount' => ['required', 'integer', 'min:0'],
            'monthly_limit' => ['required', 'integer', 'min:1'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
        ]);
        if ($validator->fails() || ($data['active_paid'] && empty($data['ends_at']))) {
            return self::FAILURE;
        }
        $active = $data['active_paid'] && Carbon::parse($data['ends_at'])->isFuture();
        $company = CompanySubscription::current();
        $company->forceFill([
            'company_name' => $data['company'],
            'plan' => $active ? 'business' : 'free',
            'billing_interval' => $data['billing_interval'],
            'price_amount' => $active ? $data['price_amount'] : 0,
            'status' => $active ? 'active' : 'canceled',
            'starts_at' => $active ? $data['starts_at'] : null,
            'ends_at' => $active ? $data['ends_at'] : null,
            'monthly_upload_limit' => $active ? $data['monthly_limit'] : 1,
            'payment_verified_at' => $active ? now() : null,
            'desktop_verified_at' => $active ? now() : null,
            'manual_payment_submission_id' => null,
            'paymongo_subscription_id' => null,
            'paymongo_customer_id' => null,
        ])->save();
        return self::SUCCESS;
    }
}
