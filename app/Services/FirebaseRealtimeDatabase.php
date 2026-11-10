<?php

namespace App\Services;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FirebaseRealtimeDatabase
{
    private const DATABASE_SCOPE = 'https://www.googleapis.com/auth/firebase.database';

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

        $request = Http::withToken($this->getAccessToken())
            ->acceptJson()
            ->timeout(20);

        $response = $method === 'get'
            ? $request->get($url)
            : $request->put($url, $body);

        if (!$response->successful()) {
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

        $credentials = new ServiceAccountCredentials(self::DATABASE_SCOPE, $credentialsPath);
        $token = $credentials->fetchAuthToken();
        $accessToken = $token['access_token'] ?? null;

        if (!is_string($accessToken) || $accessToken === '') {
            throw new RuntimeException('Google Auth tidak menghasilkan access token Firebase.');
        }

        $this->accessToken = $accessToken;

        return $this->accessToken;
    }
}