<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanySubscription extends Model
{
    protected $fillable = ['company_name', 'plan', 'billing_interval', 'price_amount', 'status', 'starts_at', 'ends_at', 'monthly_upload_limit'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'payment_verified_at' => 'datetime', 'canceled_at' => 'datetime', 'monthly_upload_limit' => 'integer', 'price_amount' => 'integer'];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1], ['company_name' => 'Ogami Client Company', 'plan' => 'free', 'billing_interval' => 'monthly', 'price_amount' => 0, 'status' => 'canceled', 'monthly_upload_limit' => 1]);
    }

    public function hasActivePaidPeriod(): bool
    {
        return $this->status === 'active'
            && $this->payment_verified_at !== null
            && ($this->paymongo_subscription_id !== null || $this->manual_payment_submission_id !== null
                || (config('services.desktop.local') && $this->desktop_verified_at !== null))
            && (! $this->starts_at || $this->starts_at->isPast())
            && (! $this->ends_at || $this->ends_at->isFuture());
    }
}
