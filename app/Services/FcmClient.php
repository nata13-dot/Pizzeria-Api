<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cliente mínimo de Firebase Cloud Messaging (API HTTP v1) con la cuenta de
 * servicio del proyecto. Sin dependencias extra: firma el JWT con OpenSSL.
 */
class FcmClient
{
    /** Errores de FCM que significan "este token ya no sirve". */
    private const DEAD_TOKEN_ERRORS = ['UNREGISTERED', 'INVALID_ARGUMENT', 'SENDER_ID_MISMATCH'];

    public function configured(): bool
    {
        return $this->credentials() !== null;
    }

    /**
     * @param  array<string, string>  $data
     * @return array{ok: bool, message_id?: string, error?: string, dead_token?: bool}
     */
    public function send(string $token, string $title, string $body, array $data, string $androidChannel, string $sound, bool $urgent): array
    {
        $credentials = $this->credentials();
        if (! $credentials) {
            return ['ok' => false, 'error' => 'NOT_CONFIGURED'];
        }

        try {
            $response = Http::withToken($this->accessToken($credentials))
                ->timeout(8)
                ->post("https://fcm.googleapis.com/v1/projects/{$credentials['project_id']}/messages:send", [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data' => $data,
                        'android' => [
                            'priority' => $urgent ? 'high' : 'normal',
                            'notification' => array_filter([
                                'channel_id' => $androidChannel,
                                'sound' => $sound === 'default' ? 'default' : $sound,
                                'default_vibrate_timings' => true,
                                'notification_priority' => $urgent ? 'PRIORITY_HIGH' : 'PRIORITY_DEFAULT',
                            ]),
                        ],
                        'webpush' => ['headers' => ['Urgency' => $urgent ? 'high' : 'normal']],
                    ],
                ]);
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'NETWORK'];
        }

        if ($response->successful()) {
            return ['ok' => true, 'message_id' => (string) $response->json('name')];
        }

        $status = (string) ($response->json('error.status') ?? 'HTTP_'.$response->status());
        $details = collect((array) $response->json('error.details'))->pluck('errorCode')->filter()->first();
        $code = (string) ($details ?? $status);

        return [
            'ok' => false,
            'error' => mb_substr($code, 0, 60),
            'dead_token' => in_array($code, self::DEAD_TOKEN_ERRORS, true) || $response->status() === 404,
        ];
    }

    /** @return array{project_id: string, client_email: string, private_key: string}|null */
    private function credentials(): ?array
    {
        $raw = trim((string) config('services.firebase.credentials_json'));
        $path = (string) config('services.firebase.credentials_path');
        if ($raw === '' && $path !== '' && is_readable($path)) {
            $raw = (string) file_get_contents($path);
        }
        if ($raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            $decoded = json_decode((string) base64_decode($raw, true), true);
        }

        return is_array($decoded) && isset($decoded['project_id'], $decoded['client_email'], $decoded['private_key']) ? $decoded : null;
    }

    private function accessToken(array $credentials): string
    {
        return Cache::remember('fcm-token:'.$credentials['project_id'], now()->addMinutes(50), function () use ($credentials): string {
            $now = time();
            $encode = fn (array $part): string => rtrim(strtr(base64_encode((string) json_encode($part, JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
            $unsigned = $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]);
            if (! openssl_sign($unsigned, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('No se pudo firmar la credencial de Firebase.');
            }
            $jwt = $unsigned.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

            return (string) Http::asForm()->timeout(8)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw()->json('access_token');
        });
    }
}
