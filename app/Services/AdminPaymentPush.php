<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AdminPaymentPush
{
    public function notifyNewSubmission(): void
    {
        $this->send('New payment for review', 'Open Ogami Admin to review the submission.', 'payment');
    }

    public function notifyNewMessage(): void
    {
        $this->send('New client message', 'Open Ogami Admin to read the message.', 'chat');
    }

    private function send(string $title, string $body, string $type): void
    {
        $encoded = config('services.firebase.service_account_base64');
        if (! is_string($encoded) || $encoded === '') {
            return;
        }

        try {
            $account = json_decode(base64_decode($encoded, true) ?: '', true, 512, JSON_THROW_ON_ERROR);
            if (empty($account['project_id']) || empty($account['client_email']) || empty($account['private_key'])) {
                throw new RuntimeException('Incomplete Firebase service account.');
            }
            $devices = DB::table('admin_push_devices')
                ->join('users', 'users.id', '=', 'admin_push_devices.user_id')
                ->whereRaw('users.is_admin = true')->limit(20)->pluck('admin_push_devices.token');
            if ($devices->isEmpty()) {
                return;
            }

            $accessToken = Cache::remember('firebase-messaging-access-token', 3000, function () use ($account) {
                $now = time();
                $encode = static fn (string $value) => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
                $header = $encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
                $claims = $encode(json_encode([
                    'iss' => $account['client_email'],
                    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                    'aud' => 'https://oauth2.googleapis.com/token',
                    'iat' => $now,
                    'exp' => $now + 3600,
                ], JSON_THROW_ON_ERROR));
                $unsigned = $header.'.'.$claims;
                if (! openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                    throw new RuntimeException('Could not prepare Firebase credentials.');
                }
                $assertion = $unsigned.'.'.$encode($signature);
                $token = Http::asForm()->timeout(5)->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ])->throw()->json('access_token');
                if (! is_string($token) || $token === '') {
                    throw new RuntimeException('Firebase access token was unavailable.');
                }
                return $token;
            });

            foreach ($devices as $device) {
                $targetField = strlen($device) > 40 ? 'token' : 'fid';
                $fallbackField = $targetField === 'token' ? 'fid' : 'token';
                $sent = $this->sendToDevice($accessToken, $account['project_id'], $targetField, $device, $title, $body, $type);
                if (! $sent['ok'] && $sent['status'] === 400) {
                    $sent = $this->sendToDevice($accessToken, $account['project_id'], $fallbackField, $device, $title, $body, $type);
                }
                if (! $sent['ok']) {
                    Log::warning('An Ogami admin payment notification could not be delivered.', [
                        'type' => $type,
                        'status' => $sent['status'],
                        'field' => $targetField,
                        'error' => $sent['error'],
                    ]);
                    if ($sent['status'] === 404) {
                        DB::table('admin_push_devices')->where('token', $device)->delete();
                    }
                }
            }
        } catch (Throwable $e) {
            // The submission remains available in the admin inbox if push is unavailable.
            Log::warning('Ogami admin payment push is unavailable.', ['error' => $e->getMessage()]);
        }
    }

    private function sendToDevice(
        string $accessToken,
        string $projectId,
        string $targetField,
        string $targetValue,
        string $title,
        string $body,
        string $type,
    ): array {
        try {
            $response = Http::withToken($accessToken)->timeout(5)->post(
                'https://fcm.googleapis.com/v1/projects/'.rawurlencode($projectId).'/messages:send',
                ['message' => [
                    $targetField => $targetValue,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['type' => $type],
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'sound' => 'default',
                            'notification_priority' => 'PRIORITY_MAX',
                        ],
                    ],
                ]]
            );

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'error' => null];
            }

            return [
                'ok' => false,
                'status' => $response->status(),
                'error' => $response->json('error.message') ?? $response->body(),
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 0, 'error' => $e->getMessage()];
        }
    }
}
