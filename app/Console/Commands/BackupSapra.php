<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Backup lewat terminal atau jadwal.
 *
 *   php artisan sapra:backup              database saja (.sql)
 *   php artisan sapra:backup --lengkap    database + berkas unggahan (.zip)
 */
class BackupSapra extends Command
{
    protected $signature = 'sapra:backup
        {--lengkap : Sertakan berkas unggahan (zip)}
        {--kode : Sertakan kode aplikasi (hanya bersama --lengkap)}
        {--keterangan=otomatis : Akhiran nama berkas}';

    protected $description = 'Buat backup database atau lengkap SIMASPRA ke storage/app/backups';

    public function handle(): int
    {
        $keterangan = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $this->option('keterangan'))) ?: null;

        try {
            $nama = $this->option('lengkap')
                ? BackupService::buatLengkap((bool) $this->option('kode'), $keterangan)
                : BackupService::buatDatabase($keterangan);
        } catch (Throwable $e) {
            $this->error('Backup gagal: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Backup selesai: '.$nama);

        return self::SUCCESS;
    }
}
