<?php

namespace Tests\Unit;

use App\Services\FirebaseRealtimeDatabase;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FirebaseRealtimeDatabaseDiagnosticTest extends TestCase
{
    private const DATABASE_URL = 'https://panicbttn2-default-rtdb.test';

    private const DATABASE_SCOPES = [
        'https://www.googleapis.com/auth/firebase.database',
        'https://www.googleapis.com/auth/userinfo.email',
    ];

    #[DataProvider('firebaseErrorCases')]
    public function test_firebase_http_error_logs_only_sanitized_metadata(
        array|string $firebaseError,
        string $expectedCategory,
        string $expectedMessage,
    ): void {
        $accessToken = 'test-access-token-must-not-be-logged';
        $sensitiveMarker = 'panic-report-private-data private_key=hidden';
        $firebase = $this->firebase();
        $this->setAccessToken($firebase, $accessToken);
        Http::fake([
            '*' => Http::response(json_encode([
                'error' => $this->appendSensitiveMarker($firebaseError, $sensitiveMarker),
            ], JSON_THROW_ON_ERROR), 401),
        ]);
        Log::shouldReceive('warning')
            ->once()
            ->with('Firebase Realtime Database request failed.', [
                'source' => 'firebase_realtime_database',
                'http_status' => 401,
                'error_category' => $expectedCategory,
                'error_message' => $expectedMessage,
            ]);

        try {
            $firebase->get(self::DATABASE_URL, 'public_panics');
            $this->fail('Expected Firebase request to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Permintaan Firebase gagal dengan HTTP 401.', $exception->getMessage());
            $this->assertStringNotContainsString($sensitiveMarker, $exception->getMessage());
            $this->assertStringNotContainsString($accessToken, $exception->getMessage());
        }

        Http::assertSent(function (Request $request) use ($accessToken): bool {
            return $request->method() === 'GET'
                && $request->url() === self::DATABASE_URL.'/public_panics.json'
                && $request->hasHeader('Authorization', 'Bearer '.$accessToken);
        });
    }

    public static function firebaseErrorCases(): array
    {
        return [
            'unauthenticated' => [
                ['status' => 'UNAUTHENTICATED', 'message' => 'request requires authentication'],
                'unauthenticated',
                'Firebase reports an unauthenticated request.',
            ],
            'invalid token' => [
                'Invalid token',
                'invalid_token',
                'Firebase reports an invalid or expired token.',
            ],
            'permission denied' => [
                'Permission denied',
                'permission_denied',
                'Firebase reports permission denied.',
            ],
            'unauthorized' => [
                'Unauthorized',
                'unauthorized',
                'Firebase reports an unauthorized request.',
            ],
            'unrecognized' => [
                'Internal backend detail',
                'unrecognized',
                'Firebase returned an unrecognized error.',
            ],
        ];
    }

    private function appendSensitiveMarker(array|string $firebaseError, string $marker): array|string
    {
        if (is_string($firebaseError)) {
            return "{$firebaseError}; {$marker}";
        }

        $firebaseError['message'] = ($firebaseError['message'] ?? '')."; {$marker}";

        return $firebaseError;
    }

    public function test_oauth_failure_is_logged_separately_without_exception_details(): void
    {
        $credentialsPath = tempnam(sys_get_temp_dir(), 'firebase-diagnostic-');
        $this->assertNotFalse($credentialsPath);
        file_put_contents($credentialsPath, 'invalid credentials payload');
        config(['services.firebase.service_account_path' => $credentialsPath]);
        Log::shouldReceive('error')
            ->once()
            ->with('Google OAuth access token acquisition failed.', [
                'source' => 'google_oauth',
                'exception_class' => RuntimeException::class,
            ]);

        try {
            $this->firebase()->get(self::DATABASE_URL, 'public_panics');
            $this->fail('Expected credential parsing to fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Google OAuth access token acquisition failed.', $exception->getMessage());
            $this->assertStringNotContainsString('invalid credentials payload', $exception->getMessage());
        } finally {
            unlink($credentialsPath);
        }

        Http::assertNothingSent();
    }
    public function test_service_account_scope_and_bearer_header_use_mocked_http_only(): void
    {
        $credentialsPath = tempnam(sys_get_temp_dir(), 'firebase-diagnostic-');
        $this->assertNotFalse($credentialsPath);
        file_put_contents($credentialsPath, $this->serviceAccountJson());
        try {
            $credentials = $this->createCredentialsFromPath($credentialsPath);
            $this->assertSame('panicbttn2', $credentials->getProjectId());
            $this->assertSame(self::DATABASE_SCOPES, explode(' ', $this->getOAuthScope($credentials)));

            $serviceScopes = (new \ReflectionClass(FirebaseRealtimeDatabase::class))
                ->getReflectionConstant('DATABASE_SCOPES')
                ->getValue();
            $this->assertSame(self::DATABASE_SCOPES, $serviceScopes);

            $firebase = $this->firebase();
            $this->setAccessToken($firebase, 'test-oauth-access-token');
            Http::fake([
                '*' => Http::response(['test-report' => ['status' => 'active']], 200),
            ]);

            $this->assertSame(
                ['test-report' => ['status' => 'active']],
                $firebase->get(self::DATABASE_URL, 'public_panics'),
            );
            Http::assertSent(function (Request $request): bool {
                return $request->method() === 'GET'
                    && $request->url() === self::DATABASE_URL.'/public_panics.json'
                    && $request->hasHeader('Authorization', 'Bearer test-oauth-access-token');
            });
            Http::assertSentCount(1);
        } finally {
            unlink($credentialsPath);
        }
    }

    public function test_service_account_project_id_must_match_expected_firebase_project(): void
    {
        $credentialsPath = tempnam(sys_get_temp_dir(), 'firebase-diagnostic-');
        $this->assertNotFalse($credentialsPath);
        file_put_contents($credentialsPath, $this->serviceAccountJson(['project_id' => 'other-project']));

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Project ID Service Account tidak cocok dengan Firebase panicbttn2.');
            $this->createCredentialsFromPath($credentialsPath);
        } finally {
            unlink($credentialsPath);
        }
    }

    public function test_service_account_client_email_must_be_present(): void
    {
        $credentialsPath = tempnam(sys_get_temp_dir(), 'firebase-diagnostic-');
        $this->assertNotFalse($credentialsPath);
        file_put_contents($credentialsPath, $this->serviceAccountJson(['client_email' => '']));

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Email Service Account Firebase tidak tersedia.');
            $this->createCredentialsFromPath($credentialsPath);
        } finally {
            unlink($credentialsPath);
        }
    }

    private function createCredentialsFromPath(string $credentialsPath): ServiceAccountCredentials
    {
        $method = new \ReflectionMethod(FirebaseRealtimeDatabase::class, 'createServiceAccountCredentials');

        return $method->invoke($this->firebase(), $credentialsPath);
    }

    private function getOAuthScope(ServiceAccountCredentials $credentials): string
    {
        $authProperty = new \ReflectionProperty(ServiceAccountCredentials::class, 'auth');
        $oauth = $authProperty->getValue($credentials);

        return $oauth->getScope();
    }

    private function serviceAccountJson(array $overrides = []): string
    {
        return json_encode(array_replace([
            'type' => 'service_account',
            'project_id' => 'panicbttn2',
            'private_key_id' => 'test-key-id',
            'private_key' => 'test-only-key-not-used-for-signing',
            'client_email' => 'firebase-test@example.invalid',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ], $overrides), JSON_THROW_ON_ERROR);
    }

    public function test_read_diagnostic_only_gets_public_panics_and_does_not_display_report_data(): void
    {
        $sensitiveMarker = 'private-panic-report-data';
        config(['services.firebase.public_url' => self::DATABASE_URL]);
        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')
            ->once()
            ->with(self::DATABASE_URL, 'public_panics')
            ->andReturn(['report-1' => ['user_id' => $sensitiveMarker]]);
        $firebase->shouldNotReceive('put');
        $this->instance(FirebaseRealtimeDatabase::class, $firebase);

        $this->artisan('firebase:diagnose-read')
            ->expectsOutput('GET public_panics berhasil; jumlah record: 1.')
            ->doesntExpectOutput($sensitiveMarker)
            ->assertExitCode(0);
    }

    private function firebase(): FirebaseRealtimeDatabase
    {
        return new FirebaseRealtimeDatabase;
    }

    private function setAccessToken(FirebaseRealtimeDatabase $firebase, string $token): void
    {
        $property = new \ReflectionProperty(FirebaseRealtimeDatabase::class, 'accessToken');
        $property->setValue($firebase, $token);
    }
}
