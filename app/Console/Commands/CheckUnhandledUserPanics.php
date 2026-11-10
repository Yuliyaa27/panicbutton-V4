<?php

namespace App\Console\Commands;

use App\Services\UnhandledUserPanicMonitor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class CheckUnhandledUserPanics extends Command
{
    protected $signature = 'panic:check-unhandled-user-panics';

    protected $description = 'Catat alert untuk laporan Panic Button User yang belum ditangani selama 24 jam.';

    public function handle(UnhandledUserPanicMonitor $monitor): int
    {
        $lock = null;
        $lockAcquired = false;

        try {
            $lock = Cache::lock('panic:check-unhandled-user-panics', 3600);
            $lockAcquired = $lock->get();

            if (! $lockAcquired) {
                $this->warn('Pemeriksaan dilewati karena proses lain masih berjalan.');

                return self::SUCCESS;
            }

            $result = $monitor->check();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Pemeriksaan laporan 24 jam gagal. Periksa konfigurasi Firebase dan log aplikasi.');

            return self::FAILURE;
        } finally {
            if ($lockAcquired) {
                $lock->release();
            }
        }

        $this->info(sprintf(
            'Laporan diperiksa: %d; alert baru: %d; dilewati: %d.',
            $result['checked'],
            $result['alerts_created'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
