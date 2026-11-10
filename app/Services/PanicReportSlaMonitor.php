<?php

namespace App\Services;

use DateTimeImmutable;
use RuntimeException;

class PanicReportSlaMonitor
{
    private const DEFAULT_THRESHOLD_MINUTES = 5;
    private const FIREBASE_PUSH_CHARS = '-0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_abcdefghijklmnopqrstuvwxyz';

    public function __construct(private FirebaseRealtimeDatabase $firebase)
    {
    }

    public function check(): array
    {
        $housingUrl = (string) config('services.firebase.perumahan_url', '');
        $publicUrl = (string) config('services.firebase.public_url', '');
        $thresholdMinutes = $this->getThresholdMinutes($publicUrl);
        $now = (int) floor(microtime(true) * 1000);
        $result = ['checked' => 0, 'alerts_created' => 0, 'skipped' => 0];

        $housing = $this->firebase->get($housingUrl, 'daftar_perumahan') ?? [];
        foreach (is_array($housing) ? $housing : [] as $housingKey => $housingName) {
            if (!is_string($housingKey) || $housingKey === '') {
                continue;
            }

            $reports = $this->firebase->get($housingUrl, "perumahan/{$housingKey}/monitor") ?? [];
            $this->checkReports(
                $publicUrl,
                'perumahan',
                "perumahan/{$housingKey}/monitor",
                $reports,
                $thresholdMinutes,
                $now,
                $result,
            );
        }

        foreach (['public_panics', 'reports'] as $path) {
            $reports = $this->firebase->get($publicUrl, $path) ?? [];
            $this->checkReports($publicUrl, 'public', $path, $reports, $thresholdMinutes, $now, $result);
        }

        return $result;
    }

    private function getThresholdMinutes(string $publicUrl): int
    {
        $settings = $this->firebase->get($publicUrl, 'system_settings/response_sla');
        $configured = is_array($settings) ? ($settings['threshold_minutes'] ?? null) : null;

        if (is_numeric($configured) && in_array((int) $configured, [1, 3, 5, 10, 15, 30], true)) {
            return (int) $configured;
        }

        return self::DEFAULT_THRESHOLD_MINUTES;
    }

    private function checkReports(
        string $publicUrl,
        string $source,
        string $basePath,
        mixed $reports,
        int $thresholdMinutes,
        int $now,
        array &$result,
    ): void {
        if (!is_array($reports)) {
            return;
        }

        foreach ($reports as $reportId => $report) {
            if (!is_string($reportId) || !is_array($report)) {
                continue;
            }

            $result['checked']++;
            $status = strtolower(trim((string) ($report['status'] ?? '')));
            $handledAt = $report['handled_at'] ?? null;

            if ($this->isHandledStatus($status) || (is_numeric($handledAt) && (int) $handledAt > 0)) {
                $result['skipped']++;
                continue;
            }

            if (!$this->isWaitingStatus($status)) {
                $result['skipped']++;
                continue;
            }

            $reportTime = $this->getReportTime($report, $reportId);
            if ($reportTime === null || $now - $reportTime <= $thresholdMinutes * 60_000) {
                $result['skipped']++;
                continue;
            }

            $reportPath = "{$basePath}/{$reportId}";
            $alertId = hash('sha256', "{$source}:{$reportPath}");
            $alertPath = "system_settings/response_sla_alerts/{$alertId}";

            if ($this->firebase->get($publicUrl, $alertPath) !== null) {
                $result['skipped']++;
                continue;
            }

            $this->firebase->put($publicUrl, $alertPath, [
                'alert_id' => $alertId,
                'source' => $source,
                'report_path' => $reportPath,
                'report_id' => $reportId,
                'report_time' => $reportTime,
                'first_overdue_at' => $now,
                'threshold_minutes' => $thresholdMinutes,
                'recorded_by' => 'scheduler',
            ]);

            $result['alerts_created']++;
        }
    }

    private function isWaitingStatus(string $status): bool
    {
        return in_array($status, ['', 'active', 'aktif', 'menunggu', 'waiting', 'pending'], true);
    }

    private function isHandledStatus(string $status): bool
    {
        return in_array($status, ['diproses', 'proses', 'processing', 'process', 'handling', 'selesai', 'completed', 'complete', 'done', 'tuntas'], true);
    }

    private function getReportTime(array $report, string $reportId): ?int
    {
        foreach (['created_at', 'timestamp', 'time', 'waktu'] as $field) {
            $timestamp = $this->parseTimestamp($report[$field] ?? null);
            if ($timestamp !== null) {
                return $timestamp;
            }
        }

        return $this->parseFirebasePushId($reportId);
    }

    private function parseTimestamp(mixed $value): ?int
    {
        if (is_int($value) || is_float($value) || (is_string($value) && ctype_digit($value))) {
            $timestamp = (int) $value;
            if ($timestamp <= 0) {
                return null;
            }

            return $timestamp < 10_000_000_000 ? $timestamp * 1000 : $timestamp;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})\s+waktu\s+(\d{2}:\d{2}(?::\d{2})?)$/i', trim($value), $match)) {
            $value = $match[1] . ' ' . $match[2];
        }

        if (preg_match('/^(\d{2})[\/-](\d{2})[\/-](\d{4})(?:\s+(?:waktu|pukul)?\s*(\d{2}:\d{2}(?::\d{2})?))?$/i', trim($value), $match)) {
            $value = sprintf('%s-%s-%s %s', $match[3], $match[2], $match[1], $match[4] ?? '00:00:00');
        }

        try {
            return (new DateTimeImmutable($value))->getTimestamp() * 1000;
        } catch (\Exception) {
            return null;
        }
    }

    private function parseFirebasePushId(string $id): ?int
    {
        if (strlen($id) < 8) {
            return null;
        }

        $timestamp = 0;
        for ($index = 0; $index < 8; $index++) {
            $digit = strpos(self::FIREBASE_PUSH_CHARS, $id[$index]);
            if ($digit === false) {
                return null;
            }

            $timestamp = $timestamp * 64 + $digit;
        }

        return $timestamp >= 1_577_836_800_000 && $timestamp <= 4_102_444_800_000
            ? $timestamp
            : null;
    }
}
