<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ChatBroadcaster
{
    public function isConfigured(): bool
    {
        return filled(config('services.pusher.app_id'))
            && filled(config('services.pusher.key'))
            && filled(config('services.pusher.secret'))
            && filled(config('services.pusher.cluster'));
    }

    public function publicConfig(): array
    {
        if (! $this->isConfigured()) {
            return ['enabled' => false];
        }

        return [
            'enabled' => true,
            'key' => (string) config('services.pusher.key'),
            'cluster' => (string) config('services.pusher.cluster'),
        ];
    }

    public function authPrivateChannel(string $socketId, string $channel): array
    {
        $key = (string) config('services.pusher.key');
        $secret = (string) config('services.pusher.secret');
        $signature = hash_hmac('sha256', $socketId.':'.$channel, $secret);

        return ['auth' => $key.':'.$signature];
    }

    public function broadcastMessage(int $clientId, array $message): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        try {
            $appId = (string) config('services.pusher.app_id');
            $key = (string) config('services.pusher.key');
            $secret = (string) config('services.pusher.secret');
            $cluster = (string) config('services.pusher.cluster');

            $body = json_encode([
                'name' => 'message.sent',
                'channels' => ['private-chat.'.$clientId, 'private-admin-chats'],
                'data' => json_encode([
                    'client_id' => $clientId,
                    'message' => $message,
                ], JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR);

            $path = '/apps/'.$appId.'/events';
            $queryParams = [
                'auth_key' => $key,
                'auth_timestamp' => (string) time(),
                'auth_version' => '1.0',
                'body_md5' => md5($body),
            ];
            ksort($queryParams);
            $queryString = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);
            $stringToSign = "POST\n{$path}\n{$queryString}";
            $signature = hash_hmac('sha256', $stringToSign, $secret);

            $url = "https://api-{$cluster}.pusher.com{$path}?{$queryString}&auth_signature={$signature}";
            Http::timeout(3)
                ->withBody($body, 'application/json')
                ->post($url)
                ->throw();
        } catch (Throwable $e) {
            Log::warning('Chat broadcast failed; fallback polling remains active.', [
                'client_id' => $clientId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
