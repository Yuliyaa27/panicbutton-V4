<?php

namespace Tests\Unit;

use App\Services\FirebaseRealtimeDatabase;
use App\Services\PanicReportSlaMonitor;
use Mockery;
use Tests\TestCase;

class PanicReportSlaMonitorTest extends TestCase
{
    public function test_it_records_one_alert_for_an_overdue_waiting_report(): void
    {
        $publicUrl = 'https://firebase-public.test';
        $housingUrl = 'https://firebase-housing.test';
        config([
            'services.firebase.public_url' => $publicUrl,
            'services.firebase.perumahan_url' => $housingUrl,
        ]);

        $reportId = '-OQ123456789';
        $report = [
            'status' => 'menunggu',
            'created_at' => now()->subMinutes(6)->valueOf(),
        ];

        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')->andReturnUsing(
            function (string $url, string $path) use ($publicUrl, $reportId, $report) {
                return match ([$url, $path]) {
                    [$publicUrl, 'system_settings/response_sla'] => ['threshold_minutes' => 5],
                    [$publicUrl, 'public_panics'] => [$reportId => $report],
                    default => null,
                };
            },
        );
        $firebase->shouldReceive('put')->once()->withArgs(
            fn (string $url, string $path, array $alert): bool =>
                $url === $publicUrl
                && str_starts_with($path, 'system_settings/response_sla_alerts/')
                && $alert['report_id'] === $reportId
                && $alert['source'] === 'public',
        );

        $result = (new PanicReportSlaMonitor($firebase))->check();

        $this->assertSame(1, $result['alerts_created']);
    }

    public function test_it_does_not_create_an_alert_for_a_report_already_being_handled(): void
    {
        $publicUrl = 'https://firebase-public.test';
        $housingUrl = 'https://firebase-housing.test';
        config([
            'services.firebase.public_url' => $publicUrl,
            'services.firebase.perumahan_url' => $housingUrl,
        ]);

        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')->andReturnUsing(
            function (string $url, string $path) use ($publicUrl) {
                return match ([$url, $path]) {
                    [$publicUrl, 'system_settings/response_sla'] => ['threshold_minutes' => 5],
                    [$publicUrl, 'public_panics'] => [
                        'report-1' => [
                            'status' => 'diproses',
                            'created_at' => now()->subMinutes(20)->valueOf(),
                        ],
                    ],
                    default => null,
                };
            },
        );
        $firebase->shouldNotReceive('put');

        $result = (new PanicReportSlaMonitor($firebase))->check();

        $this->assertSame(0, $result['alerts_created']);
        $this->assertSame(1, $result['skipped']);
    }

    public function test_it_does_not_overwrite_an_existing_alert_record(): void
    {
        $publicUrl = 'https://firebase-public.test';
        $housingUrl = 'https://firebase-housing.test';
        config([
            'services.firebase.public_url' => $publicUrl,
            'services.firebase.perumahan_url' => $housingUrl,
        ]);

        $reportId = 'report-1';
        $firebase = Mockery::mock(FirebaseRealtimeDatabase::class);
        $firebase->shouldReceive('get')->andReturnUsing(
            function (string $url, string $path) use ($publicUrl, $reportId) {
                if ($url !== $publicUrl) {
                    return null;
                }

                if ($path === 'system_settings/response_sla') {
                    return ['threshold_minutes' => 5];
                }

                if ($path === 'public_panics') {
                    return [$reportId => [
                        'status' => 'active',
                        'created_at' => now()->subMinutes(6)->valueOf(),
                    ]];
                }

                if (str_starts_with($path, 'system_settings/response_sla_alerts/')) {
                    return ['alert_id' => 'already-recorded'];
                }

                return null;
            },
        );
        $firebase->shouldNotReceive('put');

        $result = (new PanicReportSlaMonitor($firebase))->check();

        $this->assertSame(0, $result['alerts_created']);
        $this->assertSame(1, $result['skipped']);
    }
}
