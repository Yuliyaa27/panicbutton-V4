<?php

namespace App\Services;

class UnhandledUserPanicMonitor
{
    private const THRESHOLD_MILLISECONDS = 86_400_000;

    private const ALERTS_PATH = 'system_settings/unhandled_24h_alerts';

    public function __construct(private FirebaseRealtimeDatabase $firebase) {}

    public function check(?int $nowMilliseconds = null): array
    {
        $publicUrl = (string) config('services.firebase.public_url', '');
        $nowMilliseconds ??= (int) floor(microtime(true) * 1000);
        $reports = $this->firebase->get($publicUrl, 'public_panics') ?? [];
        $result = ['checked' => 0, 'alerts_created' => 0, 'skipped' => 0];

        if (! is_array($reports)) {
            return $result;
        }

        foreach ($reports as $reportId => $report) {
            if (! is_string($reportId) || ! is_array($report)) {
                continue;
            }

            $result['checked']++;
            $createdAt = $this->getEligibleCreatedAt($report, $nowMilliseconds);

            if ($createdAt === null) {
                $result['skipped']++;

                continue;
            }

            $alertId = hash('sha256', "public_panics:{$reportId}");
            $alertPath = self::ALERTS_PATH."/{$alertId}";

            if ($this->firebase->get($publicUrl, $alertPath) !== null) {
                $result['skipped']++;

                continue;
            }

            $latestReport = $this->firebase->get($publicUrl, "public_panics/{$reportId}");
            $latestCreatedAt = is_array($latestReport)
                ? $this->getEligibleCreatedAt($latestReport, $nowMilliseconds)
                : null;

            if ($latestCreatedAt === null) {
                $result['skipped']++;

                continue;
            }

            $userId = trim($latestReport['user_id']);
            $this->firebase->put($publicUrl, $alertPath, [
                'alert_id' => $alertId,
                'event_type' => 'unhandled_24h',
                'source' => 'public_panics',
                'report_id' => $reportId,
                'report_path' => "public_panics/{$reportId}",
                'user_id' => $userId,
                'report_created_at' => $latestCreatedAt,
                'threshold_ms' => self::THRESHOLD_MILLISECONDS,
                'first_overdue_at' => $nowMilliseconds,
                'state' => 'active',
                'recorded_by' => 'scheduler',
            ]);

            $result['alerts_created']++;
        }

        return $result;
    }

    private function getEligibleCreatedAt(array $report, int $nowMilliseconds): ?int
    {
        if (($report['is_guest'] ?? null) !== false) {
            return null;
        }

        $userId = $report['user_id'] ?? null;
        if (! is_string($userId) || trim($userId) === '' || strtolower(trim($userId)) === 'guest') {
            return null;
        }

        $rawStatus = $report['status'] ?? null;
        if (! is_string($rawStatus)) {
            return null;
        }

        $status = strtolower(trim($rawStatus));
        if (! in_array($status, ['active', 'menunggu'], true)) {
            return null;
        }

        $rawCreatedAt = $report['created_at'] ?? null;
        if (is_int($rawCreatedAt)) {
            $createdAt = $rawCreatedAt;
        } elseif (is_string($rawCreatedAt) && ctype_digit($rawCreatedAt)) {
            $createdAt = (int) $rawCreatedAt;
        } else {
            return null;
        }

        if ($createdAt <= 0 || $createdAt < 10_000_000_000 || $createdAt > $nowMilliseconds) {
            return null;
        }

        if ($nowMilliseconds - $createdAt < self::THRESHOLD_MILLISECONDS) {
            return null;
        }

        return $createdAt;
    }
}
