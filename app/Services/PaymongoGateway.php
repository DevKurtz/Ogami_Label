<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaymongoGateway
{
    public function mode(): string
    {
        return (string) config('services.paymongo.mode', 'disabled');
    }

    public function configured(): bool
    {
        return $this->mode() === 'test'
            && str_starts_with((string) config('services.paymongo.secret_key'), 'sk_test_')
            && str_starts_with((string) config('services.paymongo.public_key'), 'pk_test_');
    }

    public function publicKey(): string
    {
        $this->assertConfigured();
        return (string) config('services.paymongo.public_key');
    }

    public function request(): PendingRequest
    {
        $this->assertConfigured();

        return Http::baseUrl(config('services.paymongo.api_url'))
            ->withBasicAuth((string) config('services.paymongo.secret_key'), '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->withOptions(['allow_redirects' => false]);
    }

    public function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new RuntimeException('PayMongo sandbox is not configured. Add valid test keys and webhook secret to .env.');
        }
    }
}
