<?php

namespace App\Services\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Firebase Cloud Messaging, HTTP v1 API. Authenticates with a service account
 * file (FCM_CREDENTIALS); without it push is off and nothing is sent.
 */
class FcmClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /** @var array{project_id: string, client_email: string, private_key: string}|null */
    private ?array $account = null;

    public function isConfigured(): bool
    {
        $path = config('services.fcm.credentials');

        return filled($path) && is_file($path);
    }

    /**
     * @param  array<string, string>  $data
     * @return bool false when the token is no longer registered and must be forgotten
     */
    public function send(string $deviceToken, string $title, string $body, array $data = []): bool
    {
        $response = Http::withToken($this->accessToken())
            ->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$this->account()['project_id']}/messages:send", [
                'message' => [
                    'token' => $deviceToken,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => (object) array_map('strval', $data),
                    'android' => ['priority' => 'high', 'notification' => ['channel_id' => 'trips']],
                ],
            ]);

        if ($response->successful()) {
            return true;
        }
        if (collect($response->json('error.details'))->contains('errorCode', 'UNREGISTERED')) {
            return false;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey());
        }

        throw new FcmException("FCM HTTP {$response->status()}: ".$response->json('error.status'));
    }

    private function accessToken(): string
    {
        // Google tokens live for an hour.
        return Cache::remember($this->cacheKey(), now()->addMinutes(50), function (): string {
            $account = $this->account();
            $now = time();
            $unsigned = $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$this->base64Url(json_encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::TOKEN_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ]));
            if (! openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new FcmException('FCM private key is invalid.');
            }

            $response = Http::asForm()->timeout(10)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $unsigned.'.'.$this->base64Url($signature),
            ]);

            return $response->json('access_token')
                ?? throw new FcmException("FCM token request failed: HTTP {$response->status()}");
        });
    }

    /** @return array{project_id: string, client_email: string, private_key: string} */
    private function account(): array
    {
        if ($this->account === null) {
            $json = json_decode((string) @file_get_contents((string) config('services.fcm.credentials')), true);
            if (! isset($json['project_id'], $json['client_email'], $json['private_key'])) {
                throw new FcmException('FCM service account file is missing or invalid.');
            }
            $this->account = $json;
        }

        return $this->account;
    }

    private function cacheKey(): string
    {
        return 'fcm:token:'.$this->account()['client_email'];
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
