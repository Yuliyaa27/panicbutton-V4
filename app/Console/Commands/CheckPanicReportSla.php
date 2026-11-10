<?php

namespace App\Console\Commands;

use App\Services\PanicReportSlaMonitor;
use Illuminate\Console\Command;
use Throwable;

class CheckPanicReportSla extends Command
{
    protected $signature = 'panic:check-sla';

    protected $description = 'Catat peringatan untuk laporan Panic Button yang melewati batas respons.';

    public function handle(PanicReportSlaMonitor $monitor): int
    {
        try {
            $result = $monitor->check();
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Pemeriksaan SLA gagal. Periksa konfigurasi dan log aplikasi.');

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Laporan diperiksa: %d; peringatan baru: %d; dilewati: %d.',
            $result['checked'],
            $result['alerts_created'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
