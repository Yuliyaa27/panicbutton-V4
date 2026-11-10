<?php

namespace Tests\Unit;

use App\Services\FirebaseRealtimeDatabase;
use App\Services\UnhandledUserPanicMonitor;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class UnhandledUserPanicMonitorTest extends TestCase
{
    private const PUBLIC_URL = 'https://firebase-public.test';

    private const NOW = 1_800_000_000_000;

    private const THRESHOLD = 86_400_000;

    public function test_report_one_millisecond_before_24_hours_does_not_create_an_alert(): void
    {
        $result = $this->checkReport([
            'created_at' => self::NOW - self::THRESHOLD + 1,
        ]);

        $this->assertSame(0, $result['alerts_created']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_report_exactly_24_hours_old_creates_an_alert(): void
    {
        $reportId = 'user-panic-1';
        $result = $this->checkReport([
            'created_at' => self::NOW - self::THRESHOLD,
        ], $reportId);

        $this->assertSame(1, $result['alerts_created']);
    }

    public function test_report_older_than_24_hours_creates_an_alert(): void
    {
        $result = $this->checkReport([
            'created_at' => self::NOW - self::THRESHOLD - 1,
        ]);

        $this->assertSame(1, $result['alerts_created']);
    }

    public function test_processing_report_does_not_create_an_alert(): void
    {
        $result = $this->checkReport(['status' => 'diproses']);

        $this->assertSame(0, $result['alerts_created']);
    }

    public function test_completed_report_does_not_create_an_alert(): void
    {
        $result = $this->checkReport(['status' => 'selesai']);

        $this->assertSame(0, $result['alerts_created']);
    }

    public function test_guest_report_does_not_create_an_alert(): void
    {
        $result = $this->checkReport(['is_guest' => true]);

        $this->assertSame(0, $result['alerts_created']);
    }

    public function test_report_without_a_user_id_does_not_create_an_alert(): void
    {
        $result = $this->checkReport(['user_id' => '']);

        $this->assertSame(0, $result['alerts_created']);
    }

    public function test_invalid_or_future_timestamps_do_not_create_an_alert(): void
    {
        foreach ([null, 0, 'not-a-timestamp', (int) (self::NOW / 1000), self::NOW + 1] as $createdAt) {
            $result = $this->checkReport(['created_at' => $createdAt]);

            $this->assertSame(0, $result['alerts_created']);
            $this->assertSame(1, $result['skipped']);
        }
    }

    public function test_existing_alert_is_not_created_again(): void
    {
        $reportId = 'user-panic-1';
        $alertId = hash('sha256', "public_panics:{$reportId}");
        $result = $this->checkReport(
            ['created_at' => self::NOW - self::THRESHOLD],
            $reportId,
            [$alertId => ['alert_id' => $alertId]],
        );

        $this->assertSame(0, $result['alerts_created']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_report_that_becomes_handled_during_check_does_not_create_an_alert(): void
    {
        config(['services.firebase.public_url' => self::PUBLIC_URL]);

        $reportId = 'user-panic-1';
        $initialReport = $this->report([
            'created_at' => self::NOW - self::THRESHOLD,
        ]);
        $latestReport = array_replace($initialReport, ['status' => 'diproses']);

        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')->andReturnUsing(
            function (string $url, string $path) use ($reportId, $initialReport, $latestReport) {
                return match ($path) {
                    'public_panics' => [$reportId => $initialReport],
                    "public_panics/{$reportId}" => $latestReport,
                    default => null,
                };
            },
        );
        $firebase->shouldNotReceive('put');

        $result = (new UnhandledUserPanicMonitor($firebase))->check(self::NOW);

        $this->assertSame(0, $result['alerts_created']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_command_returns_failure_when_firebase_is_unavailable(): void
    {
        config(['services.firebase.public_url' => self::PUBLIC_URL]);

        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')
            ->once()
            ->with(self::PUBLIC_URL, 'public_panics')
            ->andThrow(new RuntimeException('Firebase is unavailable.'));
        $this->instance(FirebaseRealtimeDatabase::class, $firebase);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once();
        Cache::shouldReceive('lock')
            ->once()
            ->with('panic:check-unhandled-user-panics', 3600)
            ->andReturn($lock);

        $this->artisan('panic:check-unhandled-user-panics')
            ->expectsOutputToContain('Pemeriksaan laporan 24 jam gagal')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_command_skips_when_another_check_holds_the_lock(): void
    {
        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldNotReceive('get');
        $this->instance(FirebaseRealtimeDatabase::class, $firebase);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(false);
        $lock->shouldNotReceive('release');
        Cache::shouldReceive('lock')
            ->once()
            ->with('panic:check-unhandled-user-panics', 3600)
            ->andReturn($lock);

        $this->artisan('panic:check-unhandled-user-panics')
            ->expectsOutputToContain('proses lain masih berjalan')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_completed_english_status_and_unknown_status_do_not_create_alerts(): void
    {
        foreach (['completed', 'unknown', ''] as $status) {
            $result = $this->checkReport(['status' => $status]);

            $this->assertSame(0, $result['alerts_created']);
            $this->assertSame(1, $result['skipped']);
        }
    }

    public function test_alert_uses_the_deterministic_id_and_simulated_time(): void
    {
        $reportId = 'user-panic-1';
        $expectedAlertId = hash('sha256', "public_panics:{$reportId}");
        $expectedAlert = [
            'alert_id' => $expectedAlertId,
            'event_type' => 'unhandled_24h',
            'source' => 'public_panics',
            'report_id' => $reportId,
            'report_path' => "public_panics/{$reportId}",
            'user_id' => 'user-1',
            'report_created_at' => self::NOW - self::THRESHOLD,
            'threshold_ms' => self::THRESHOLD,
            'first_overdue_at' => self::NOW,
            'state' => 'active',
            'recorded_by' => 'scheduler',
        ];
        $firebase = $this->firebaseForReports(
            [$reportId => $this->report(['created_at' => self::NOW - self::THRESHOLD])],
            [],
        );
        $firebase->shouldReceive('put')
            ->once()
            ->with(self::PUBLIC_URL, "system_settings/unhandled_24h_alerts/{$expectedAlertId}", $expectedAlert);

        $result = (new UnhandledUserPanicMonitor($firebase))->check(self::NOW);

        $this->assertSame(1, $result['alerts_created']);
    }

    private function checkReport(
        array $overrides = [],
        string $reportId = 'user-panic-1',
        array $existingAlerts = [],
    ): array {
        $report = $this->report($overrides);
        $firebase = $this->firebaseForReports([$reportId => $report], $existingAlerts);
        $firebase->shouldReceive('put')->zeroOrMoreTimes();

        return (new UnhandledUserPanicMonitor($firebase))->check(self::NOW);
    }

    private function firebaseForReports(array $reports, array $existingAlerts): FirebaseRealtimeDatabase
    {
        config(['services.firebase.public_url' => self::PUBLIC_URL]);

        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')->andReturnUsing(
            function (string $url, string $path) use ($reports, $existingAlerts) {
                if ($url !== self::PUBLIC_URL) {
                    return null;
                }

                if ($path === 'public_panics') {
                    return $reports;
                }

                if (str_starts_with($path, 'public_panics/')) {
                    return $reports[substr($path, strlen('public_panics/'))] ?? null;
                }

                if (str_starts_with($path, 'system_settings/unhandled_24h_alerts/')) {
                    $alertId = substr($path, strlen('system_settings/unhandled_24h_alerts/'));

                    return $existingAlerts[$alertId] ?? null;
                }

                return null;
            },
        );

        return $firebase;
    }

    private function report(array $overrides = []): array
    {
        return array_replace([
            'is_guest' => false,
            'user_id' => 'user-1',
            'status' => 'active',
            'created_at' => self::NOW - self::THRESHOLD,
        ], $overrides);
    }
}
