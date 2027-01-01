<?php

namespace App\Console\Commands;

use App\Services\FirebaseRealtimeDatabase;
use Illuminate\Console\Command;
use Throwable;

class DiagnoseFirebaseRead extends Command
{
    protected $signature = 'firebase:diagnose-read';

    protected $description = 'Uji baca read-only ke node public_panics tanpa menampilkan datanya.';

    public function handle(FirebaseRealtimeDatabase $firebase): int
    {
        $publicUrl = (string) config('services.firebase.public_url', '');

        try {
            $reports = $firebase->get($publicUrl, 'public_panics');
        } catch (Throwable) {
            $this->error('Uji baca Firebase gagal. Periksa log aplikasi untuk kategori error yang sudah disaring.');

            return self::FAILURE;
        }

        if ($reports === null) {
            $this->info('GET public_panics berhasil; node kosong atau belum ada.');

            return self::SUCCESS;
        }

        if (is_array($reports)) {
            $this->info(sprintf('GET public_panics berhasil; jumlah record: %d.', count($reports)));

            return self::SUCCESS;
        }

        $this->info('GET public_panics berhasil; node berisi data non-array yang tidak ditampilkan.');

        return self::SUCCESS;
    }
}
