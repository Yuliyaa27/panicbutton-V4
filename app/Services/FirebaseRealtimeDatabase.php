<?php

namespace App\Services;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class FirebaseRealtimeDatabase
{
    private const EXPECTED_PROJECT_ID = 'panicbttn2';

    private const DATABASE_SCOPES = [
        'https://www.googleapis.com/auth/firebase.database',
        'https://www.googleapis.com/auth/userinfo.email',
    ];

    private ?string $accessToken = null;

    public function get(string $databaseUrl, string $path): mixed
    {
        return $this->request('get', $databaseUrl, $path);
    }

    public function put(string $databaseUrl, string $path, mixed $value): mixed
    {
        return $this->request('put', $databaseUrl, $path, $value);
    }

    private function request(string $method, string $databaseUrl, string $path, mixed $body = null): mixed
    {
        if ($databaseUrl === '') {
            throw new RuntimeException('Firebase Realtime Database URL belum dikonfigurasi.');
        }

        $segments = array_map('rawurlencode', array_filter(explode('/', trim($path, '/')), 'strlen'));
        $url = rtrim($databaseUrl, '/') . '/' . implode('/', $segments) . '.json';

        try {
            $accessToken = $this->getAccessToken();
        } catch (Throwable $exception) {
            Log::error('Google OAuth access token acquisition failed.', [
                'source' => 'google_oauth',
                'exception_class' => $exception::class,
            ]);

            throw new RuntimeException('Google OAuth access token acquisition failed.');
        }

        $request = Http::withToken($accessToken)
            ->acceptJson()
            ->timeout(20);

        $response = $method === 'get'
            ? $request->get($url)
            : $request->put($url, $body);

        if (!$response->successful()) {
            $errorDetails = $this->getFirebaseErrorDetails($response->body());

            Log::warning('Firebase Realtime Database request failed.', [
                'source' => 'firebase_realtime_database',
                'http_status' => $response->status(),
                'error_category' => $errorDetails['category'],
                'error_message' => $errorDetails['message'],
            ]);

            throw new RuntimeException('Permintaan Firebase gagal dengan HTTP ' . $response->status() . '.');
        }

        return $response->json();
    }

    private function getAccessToken(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }

        $credentialsPath = (string) config('services.firebase.service_account_path', '');
        if ($credentialsPath === '' || !is_file($credentialsPath)) {
            throw new RuntimeException('File service account Firebase belum dikonfigurasi pada server.');
        }

        $credentials = $this->createServiceAccountCredentials($credentialsPath);
        $token = $credentials->fetchAuthToken();
        $accessToken = $token['access_token'] ?? null;

        if (!is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Google Auth tidak menghasilkan access token Firebase.');
        }

        $this->accessToken = $accessToken;

        return $this->accessToken;
    }

    private function createServiceAccountCredentials(string $credentialsPath): ServiceAccountCredentials
    {
        if (!is_readable($credentialsPath)) {
            throw new RuntimeException('File service account Firebase tidak dapat dibaca.');
        }

        $json = file_get_contents($credentialsPath);
        if (!is_string($json)) {
            throw new RuntimeException('File service account Firebase tidak dapat dibaca.');
        }

        try {
            $serviceAccount = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RuntimeException('File service account Firebase berisi JSON yang tidak valid.');
        }

        if (!is_array($serviceAccount)
            || ($serviceAccount['project_id'] ?? null) !== self::EXPECTED_PROJECT_ID
        ) {
            throw new RuntimeException('Project ID Service Account tidak cocok dengan Firebase panicbttn2.');
        }

        if (!is_string($serviceAccount['client_email'] ?? null)
            || trim($serviceAccount['client_email']) === ''
        ) {
            throw new RuntimeException('Email Service Account Firebase tidak tersedia.');
        }

        return new ServiceAccountCredentials(self::DATABASE_SCOPES, $serviceAccount);
    }

    private function getFirebaseErrorDetails(string $body): array
    {
        $payload = json_decode($body, true);
        $error = is_array($payload) ? ($payload['error'] ?? null) : null;
        $messages = is_string($error)
            ? [$error]
            : (is_array($error) ? [$error['status'] ?? '', $error['message'] ?? ''] : []);

        $message = strtolower(implode(' ', array_filter($messages, 'is_string')));

        $category = match (true) {
            str_contains($message, 'permission denied'),
            str_contains($message, 'permission_denied') => 'permission_denied',
            str_contains($message, 'invalid token'),
            str_contains($message, 'expired token'),
            str_contains($message, 'invalid jwt'),
            str_contains($message, 'expired jwt') => 'invalid_token',
            str_contains($message, 'unauthenticated') => 'unauthenticated',
            str_contains($message, 'unauthorized') => 'unauthorized',
            default => 'unrecognized',
        };

        $safeMessages = [
            'unauthenticated' => 'Firebase reports an unauthenticated request.',
            'invalid_token' => 'Firebase reports an invalid or expired token.',
            'permission_denied' => 'Firebase reports permission denied.',
            'unauthorized' => 'Firebase reports an unauthorized request.',
            'unrecognized' => 'Firebase returned an unrecognized error.',
        ];

        return [
            'category' => $category,
            'message' => $safeMessages[$category],
        ];
    }
}
