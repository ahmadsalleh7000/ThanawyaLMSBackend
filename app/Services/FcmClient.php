<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Minimal Firebase Cloud Messaging HTTP v1 client: signs a service-account JWT
 * with openssl, exchanges it for an OAuth token (cached), and sends one message.
 */
class FcmClient
{
    public const SENT = 'sent';

    public const UNREGISTERED = 'unregistered';

    public const REJECTED = 'rejected';

    public function configured(): bool
    {
        return filled(config('services.fcm.credentials'));
    }

    /** @throws RuntimeException on transient failures so the queue retries. */
    public function send(array $message): string
    {
        $credentials = $this->credentials();
        $response = Http::withToken($this->accessToken($credentials))->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", ['message' => $message]);

        if ($response->successful()) {
            return self::SENT;
        }
        $errorCode = collect($response->json('error.details', []))->pluck('errorCode')->filter()->first();
        if ($response->status() === 404 || $errorCode === 'UNREGISTERED') {
            return self::UNREGISTERED;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey($credentials));
        }
        if ($response->status() === 400) {
            return self::REJECTED;
        }

        throw new RuntimeException("FCM send failed with HTTP {$response->status()}.");
    }

    private function credentials(): array
    {
        $path = config('services.fcm.credentials');
        $json = is_string($path) && is_readable($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (! is_array($json) || ! isset($json['client_email'], $json['private_key'], $json['project_id'])) {
            throw new RuntimeException('FCM_CREDENTIALS does not point to a readable service-account JSON file.');
        }

        return $json;
    }

    private function cacheKey(array $credentials): string
    {
        return 'fcm.access_token.'.sha1($credentials['client_email']);
    }

    private function accessToken(array $credentials): string
    {
        return Cache::remember($this->cacheKey($credentials), now()->addMinutes(50), function () use ($credentials): string {
            $tokenUri = $credentials['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $now = time();
            $segments = [
                $this->base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)),
                $this->base64Url(json_encode([
                    'iss' => $credentials['client_email'],
                    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                    'aud' => $tokenUri,
                    'iat' => $now,
                    'exp' => $now + 3600,
                ], JSON_THROW_ON_ERROR)),
            ];
            if (! openssl_sign(implode('.', $segments), $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('Could not sign the FCM service-account assertion.');
            }
            $segments[] = $this->base64Url($signature);

            $response = Http::asForm()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => implode('.', $segments),
            ]);
            if (! $response->successful() || ! is_string($response->json('access_token'))) {
                throw new RuntimeException("FCM OAuth token request failed with HTTP {$response->status()}.");
            }

            return $response->json('access_token');
        });
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
