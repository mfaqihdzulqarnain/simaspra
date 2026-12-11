<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Cadangan (backup) dan pemulihan (restore) SIMASPRA.
 *
 * Jenis cadangan:
 * - Database : satu berkas .sql berisi struktur dan isi seluruh tabel
 * - Lengkap  : satu berkas .zip berisi database.sql, berkas unggahan
 *              (storage/app/public: foto aset, dokumen, logo), dan
 *              opsional salinan kode aplikasi
 *
 * Nama berkas memakai tanggal dan jam pembuatan (WIB), misalnya
 *   simaspra-db-2026-12-11_110215.sql
 *   simaspra-lengkap-2026-12-11_110215.zip
 *   simaspra-db-2026-12-11_110215-sebelum-pulih.sql
 *
 * Berkas disimpan di storage/app/backups (tidak bisa diakses dari web).
 *
 * Pemulihan hanya mengembalikan database dan berkas unggahan.
 * Kode aplikasi di dalam zip TIDAK pernah ditimpa dari halaman web,
 * karena mengunggah berkas PHP lewat browser membuka celah keamanan.
 * Kode dipulihkan lewat Git atau File Manager hosting.
 *
 * Dump SQL ditulis dengan PHP murni (PDO), tidak memerlukan mysqldump,
 * sehingga tetap jalan di hosting bersama yang menonaktifkan exec().
 */
class BackupService
{
    /** Jumlah berkas cadangan yang disimpan; yang paling lama dihapus otomatis */
    public const MAKS_SIMPAN = 20;

    /** Tabel yang hanya dicadangkan strukturnya (isinya sementara) */
    public const TANPA_DATA = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches'];

    /** Jumlah baris per perintah INSERT */
    protected const BARIS_PER_INSERT = 200;

    /** Pola nama berkas yang sah */
    public const POLA_NAMA = '/^simaspra-(db|lengkap|unggahan)-\d{4}-\d{2}-\d{2}_\d{6}(-[a-z0-9-]+)?\.(sql|zip)$/';

    /** Isi kode aplikasi yang ikut bila "sertakan kode" dipilih */
    protected const KODE_FOLDER = ['app', 'bootstrap', 'config', 'database', 'lang', 'public', 'resources', 'routes'];

    protected const KODE_BERKAS = ['artisan', 'composer.json', 'composer.lock', 'package.json', 'vite.config.js'];

    /** Bagian kode yang tidak pernah ikut dicadangkan */
    protected const KODE_KECUALI = ['bootstrap/cache', 'public/storage', 'public/hot', 'database/database.sqlite'];

    /* ============================== Daftar ============================== */

    public static function dir(): string
    {
        $dir = storage_path('app/backups');

        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        // Lapisan pengaman tambahan bila storage pernah terbuka ke web
        if (! File::exists($dir.'/.htaccess')) {
            File::put($dir.'/.htaccess', "Require all denied\nDeny from all\n");
        }

        return $dir;
    }

    /**
     * Daftar cadangan, terbaru di atas.
     *
     * @return array<string, array{nama: string, jenis: string, ukuran: int, dibuat: Carbon, keterangan: ?string}>
     */
    public static function daftar(): array
    {
        $hasil = [];

        foreach (File::files(static::dir()) as $berkas) {
            $nama = $berkas->getFilename();

            if (! preg_match(self::POLA_NAMA, $nama, $m)) {
                continue;
            }

            $hasil[$nama] = [
                'nama' => $nama,
                'jenis' => match ($m[1]) {
                    'db' => 'Database',
                    'lengkap' => 'Lengkap',
                    default => 'Unggahan',
                },
                'ukuran' => $berkas->getSize(),
                'dibuat' => Carbon::createFromTimestamp($berkas->getMTime())->timezone('Asia/Jakarta'),
                'keterangan' => isset($m[2]) && $m[2] !== '' ? str_replace('-', ' ', ltrim($m[2], '-')) : null,
            ];
        }

        uasort($hasil, fn ($a, $b) => $b['dibuat'] <=> $a['dibuat']);

        return $hasil;
    }

    /** Jalur lengkap berkas cadangan, atau null bila nama tidak sah / tidak ada */
    public static function jalur(string $nama): ?string
    {
        $nama = basename($nama);

        if (! preg_match(self::POLA_NAMA, $nama)) {
            return null;
        }

        $path = static::dir().DIRECTORY_SEPARATOR.$nama;

        return File::exists($path) ? $path : null;
    }

    public static function hapus(string $nama): bool
    {
        $path = static::jalur($nama);

        if (! $path) {
            return false;
        }

        static::catat('Menghapus cadangan '.$nama);

        return File::delete($path);
    }

    public static function namaBaru(string $jenis, string $ekstensi, ?string $keterangan = null): string
    {
        $waktu = now()->timezone('Asia/Jakarta')->format('Y-m-d_His');

        return 'simaspra-'.$jenis.'-'.$waktu.($keterangan ? '-'.$keterangan : '').'.'.$ekstensi;
    }

    /* ============================== Membuat ============================== */

    /** Cadangan database saja (.sql). Mengembalikan nama berkas. */
    public static function buatDatabase(?string $keterangan = null): string
    {
        static::siapkanProses();

        $nama = static::namaBaru('db', 'sql', $keterangan);
        $path = static::dir().DIRECTORY_SEPARATOR.$nama;

        try {
            static::dumpKe($path);
        } catch (Throwable $e) {
            File::delete($path);

            throw $e;
        }

        static::catat('Membuat cadangan database '.$nama);
        static::rapikan();

        return $nama;
    }

    /** Cadangan lengkap (.zip): database + berkas unggahan (+ kode). Mengembalikan nama berkas. */
    public static function buatLengkap(bool $denganKode = false, ?string $keterangan = null): string
    {
        static::siapkanProses();

        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP zip belum aktif di server.');
        }

        $nama = static::namaBaru('lengkap', 'zip', $keterangan);
        $path = static::dir().DIRECTORY_SEPARATOR.$nama;
        $sql = tempnam(sys_get_temp_dir(), 'sapra-sql-');

        try {
            static::dumpKe($sql);

            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Berkas zip tidak bisa dibuat di '.$path);
            }

            $zip->addFile($sql, 'database.sql');

            $jumlahBerkas = static::tambahFolder($zip, storage_path('app/public'), 'storage');

            if ($denganKode) {
                foreach (self::KODE_FOLDER as $folder) {
                    static::tambahFolder($zip, base_path($folder), 'kode/'.$folder, base_path());
                }

                foreach (self::KODE_BERKAS as $berkas) {
                    if (File::exists(base_path($berkas))) {
                        $zip->addFile(base_path($berkas), 'kode/'.$berkas);
                    }
                }
            }

            $zip->addFromString('manifest.json', json_encode([
                'aplikasi' => 'SIMASPRA',
                'jenis' => 'lengkap',
                'dibuat' => now()->timezone('Asia/Jakarta')->toIso8601String(),
                'oleh' => Auth::user()?->name ?? 'sistem',
                'basis_data' => DB::connection()->getDatabaseName(),
                'isi' => array_values(array_filter([
                    'database.sql',
                    'storage/ ('.$jumlahBerkas.' berkas)',
                    $denganKode ? 'kode/' : null,
                ])),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            $zip->addFromString('BACA-SAYA.txt', implode("\n", [
                'Cadangan SIMASPRA',
                '',
                'database.sql : struktur dan isi database (MySQL/MariaDB)',
                'storage/     : isi storage/app/public (foto, dokumen, logo)',
                'kode/        : salinan kode aplikasi, bila disertakan. Tanpa .env dan vendor.',
                '',
                'Pulihkan lewat menu Backup & Restore di panel admin.',
                'Kode aplikasi tidak dipulihkan otomatis; gunakan Git atau File Manager hosting.',
            ]));

            $zip->close();
        } catch (Throwable $e) {
            File::delete($path);

            throw $e;
        } finally {
            @unlink($sql);
        }

        static::catat('Membuat cadangan lengkap '.$nama.($denganKode ? ' (dengan kode)' : ''));
        static::rapikan();

        return $nama;
    }

    /* ============================= Memulihkan ============================= */

    /**
     * Pulihkan dari berkas .sql atau .zip.
     * Sebelum memulihkan, database saat ini otomatis dicadangkan dulu.
     *
     * @return array{cadangan_sebelum: string, perintah_sql: int, berkas: int}
     */
    public static function pulihkan(string $path): array
    {
        static::siapkanProses();

        $ekstensi = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if (! in_array($ekstensi, ['sql', 'zip'], true)) {
            throw new RuntimeException('Format berkas harus .sql atau .zip.');
        }

        // Periksa isi berkas lebih dulu, sebelum mengubah apa pun
        $zip = null;
        $sqlSementara = null;

        if ($ekstensi === 'zip') {
            $zip = new ZipArchive;

            if ($zip->open($path) !== true) {
                throw new RuntimeException('Berkas zip rusak atau tidak bisa dibuka.');
            }

            $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);

            if (($manifest['aplikasi'] ?? null) !== 'SIMASPRA' || $zip->locateName('database.sql') === false) {
                $zip->close();

                throw new RuntimeException('Zip ini bukan berkas cadangan SIMASPRA (manifest.json atau database.sql tidak ada).');
            }

            $sqlSementara = tempnam(sys_get_temp_dir(), 'sapra-pulih-');
            File::put($sqlSementara, '');
            $baca = $zip->getStream('database.sql');
            $tulis = fopen($sqlSementara, 'wb');
            stream_copy_to_stream($baca, $tulis);
            fclose($baca);
            fclose($tulis);

            $sqlPath = $sqlSementara;
        } else {
            $sqlPath = $path;
        }

        static::pastikanSqlSah($sqlPath);

        // Jaring pengaman
        $cadanganSebelum = static::buatDatabase('sebelum-pulih');

        try {
            $perintah = static::imporSql($sqlPath);

            // Koneksi baru agar SQL_MODE dari berkas dump tidak terbawa
            DB::reconnect();
            $berkas = $zip ? static::pulihkanBerkas($zip) : 0;
        } finally {
            $zip?->close();

            if ($sqlSementara) {
                @unlink($sqlSementara);
            }
        }

        static::bersihkanCache();
        static::catat('Memulihkan dari '.basename($path).' ('.$perintah.' perintah SQL, '.$berkas.' berkas). Cadangan sebelum pulih: '.$cadanganSebelum);

        return [
            'cadangan_sebelum' => $cadanganSebelum,
            'perintah_sql' => $perintah,
            'berkas' => $berkas,
        ];
    }

    /**
     * Simpan berkas unggahan ke folder cadangan dengan nama yang sah.
     * Nama asli dipakai bila sudah sesuai pola, selain itu diberi nama "unggahan".
     */
    public static function simpanUnggahan(string $sumber, string $namaAsli): string
    {
        $ekstensi = strtolower(pathinfo($namaAsli, PATHINFO_EXTENSION));

        if (! in_array($ekstensi, ['sql', 'zip'], true)) {
            throw new RuntimeException('Format berkas harus .sql atau .zip.');
        }

        $nama = preg_match(self::POLA_NAMA, basename($namaAsli)) && ! File::exists(static::dir().'/'.basename($namaAsli))
            ? basename($namaAsli)
            : static::namaBaru('unggahan', $ekstensi);

        File::move($sumber, static::dir().DIRECTORY_SEPARATOR.$nama);

        return $nama;
    }

    /* =============================== SQL ================================ */

    protected static function dumpKe(string $path): void
    {
        $koneksi = DB::connection();
        $driver = $koneksi->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Backup database hanya mendukung MySQL/MariaDB (koneksi saat ini: '.$driver.').');
        }

        $pdo = $koneksi->getPdo();
        $h = fopen($path, 'wb');

        if (! $h) {
            throw new RuntimeException('Tidak bisa menulis ke '.$path);
        }

        $bufferedAwal = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);

        try {
            fwrite($h, "-- SIMASPRA backup\n");
            fwrite($h, '-- Dibuat   : '.now()->timezone('Asia/Jakarta')->format('Y-m-d H:i:s')." WIB\n");
            fwrite($h, '-- Database : '.$koneksi->getDatabaseName()."\n");
            fwrite($h, '-- Oleh     : '.(Auth::user()?->name ?? 'sistem')."\n\n");
            fwrite($h, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n");

            $tabel = array_map(
                fn ($r) => $r[0],
                $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM),
            );

            foreach ($tabel as $t) {
                $buat = $pdo->query('SHOW CREATE TABLE `'.$t.'`')->fetch(PDO::FETCH_NUM)[1];

                fwrite($h, "-- ----------------------------------------\n-- Tabel `{$t}`\n-- ----------------------------------------\n");
                fwrite($h, "DROP TABLE IF EXISTS `{$t}`;\n{$buat};\n\n");

                if (in_array($t, self::TANPA_DATA, true)) {
                    continue;
                }

                // Baca bertahap agar tabel besar tidak menghabiskan memori
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $stmt = $pdo->query('SELECT * FROM `'.$t.'`');
                $baris = [];

                while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                    $baris[] = '('.implode(',', array_map(
                        fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v),
                        $row,
                    )).')';

                    if (count($baris) >= self::BARIS_PER_INSERT) {
                        fwrite($h, "INSERT INTO `{$t}` VALUES\n".implode(",\n", $baris).";\n");
                        $baris = [];
                    }
                }

                if ($baris) {
                    fwrite($h, "INSERT INTO `{$t}` VALUES\n".implode(",\n", $baris).";\n");
                }

                $stmt->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $bufferedAwal);
                fwrite($h, "\n");
            }

            fwrite($h, "SET FOREIGN_KEY_CHECKS=1;\n-- Selesai\n");
        } finally {
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $bufferedAwal);
            fclose($h);
        }
    }

    /** Tolak berkas .sql yang bukan cadangan SIMASPRA atau mysqldump */
    protected static function pastikanSqlSah(string $path): void
    {
        $h = fopen($path, 'rb');
        $awal = $h ? (string) fread($h, 2048) : '';

        if ($h) {
            fclose($h);
        }

        $dikenal = str_contains($awal, '-- SIMASPRA backup')
            || str_contains($awal, '-- MySQL dump')
            || str_contains($awal, '-- MariaDB dump');

        if (! $dikenal) {
            throw new RuntimeException('Berkas SQL tidak dikenali. Gunakan berkas hasil Backup SIMASPRA atau mysqldump.');
        }
    }

    /**
     * Jalankan berkas SQL baris demi baris.
     * Satu perintah berakhir pada baris yang diakhiri titik koma.
     * Aman untuk hasil dump di atas karena baris baru di dalam data sudah di-escape.
     */
    protected static function imporSql(string $path): int
    {
        $pdo = DB::connection()->getPdo();
        $h = fopen($path, 'rb');

        if (! $h) {
            throw new RuntimeException('Berkas SQL tidak bisa dibaca.');
        }

        $buffer = '';
        $jumlah = 0;

        try {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=0');

            while (($baris = fgets($h)) !== false) {
                $bersih = rtrim($baris, "\r\n");

                if ($buffer === '' && ($bersih === '' || str_starts_with($bersih, '--') || str_starts_with($bersih, '#'))) {
                    continue;
                }

                $buffer .= $baris;

                if (str_ends_with(rtrim($bersih), ';')) {
                    $pdo->exec($buffer);
                    $buffer = '';
                    $jumlah++;
                }
            }

            if (trim($buffer) !== '') {
                $pdo->exec($buffer);
                $jumlah++;
            }
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Pemulihan berhenti pada perintah ke-'.($jumlah + 1).': '.$e->getMessage()
                .'. Database bisa dikembalikan dari cadangan "sebelum-pulih".',
                0,
                $e,
            );
        } finally {
            fclose($h);

            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            } catch (Throwable) {
                // koneksi bisa terputus bila galat di atas fatal
            }
        }

        return $jumlah;
    }

    /* =============================== Berkas =============================== */

    protected static function tambahFolder(ZipArchive $zip, string $folder, string $awalan, ?string $dasarKecuali = null): int
    {
        if (! File::isDirectory($folder)) {
            return 0;
        }

        $jumlah = 0;
        $folder = rtrim($folder, DIRECTORY_SEPARATOR);

        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iter as $item) {
            if ($item->isLink() || ! $item->isFile()) {
                continue;
            }

            $relatif = str_replace('\\', '/', substr($item->getPathname(), strlen($folder) + 1));

            if ($dasarKecuali) {
                $dariDasar = str_replace('\\', '/', substr($item->getPathname(), strlen(rtrim($dasarKecuali, DIRECTORY_SEPARATOR)) + 1));

                if (collect(self::KODE_KECUALI)->contains(fn ($k) => $dariDasar === $k || str_starts_with($dariDasar, $k.'/'))) {
                    continue;
                }
            }

            if (basename($relatif) === '.env' || str_starts_with(basename($relatif), '.env.')) {
                continue;
            }

            $zip->addFile($item->getPathname(), $awalan.'/'.$relatif);
            $jumlah++;
        }

        return $jumlah;
    }

    /** Kembalikan isi storage/ di zip ke storage/app/public. Berkas lain yang sudah ada tidak dihapus. */
    protected static function pulihkanBerkas(ZipArchive $zip): int
    {
        $tujuanDasar = storage_path('app/public');
        $jumlah = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nama = (string) $zip->getNameIndex($i);

            if (! str_starts_with($nama, 'storage/') || str_ends_with($nama, '/')) {
                continue;
            }

            $relatif = substr($nama, strlen('storage/'));

            // Cegah zip slip: jalur keluar dari folder tujuan
            if ($relatif === ''
                || str_contains($relatif, '..')
                || str_starts_with($relatif, '/')
                || str_contains($relatif, '\\')
                || preg_match('/^[a-zA-Z]:/', $relatif)
                || preg_match('/\.(php\d?|phtml|phar)$/i', $relatif)) {
                continue;
            }

            $tujuan = $tujuanDasar.'/'.$relatif;
            File::ensureDirectoryExists(dirname($tujuan));

            $baca = $zip->getStream($nama);

            if (! $baca) {
                continue;
            }

            $tulis = fopen($tujuan, 'wb');
            stream_copy_to_stream($baca, $tulis);
            fclose($baca);
            fclose($tulis);
            $jumlah++;
        }

        return $jumlah;
    }

    /* =============================== Lainnya =============================== */

    protected static function siapkanProses(): void
    {
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        ignore_user_abort(true);
    }

    /** Hapus cadangan paling lama bila melebihi MAKS_SIMPAN */
    protected static function rapikan(): void
    {
        $semua = array_values(static::daftar());

        foreach (array_slice($semua, self::MAKS_SIMPAN) as $lama) {
            File::delete(static::dir().DIRECTORY_SEPARATOR.$lama['nama']);
        }
    }

    protected static function bersihkanCache(): void
    {
        foreach (['cache:clear', 'permission:cache-reset'] as $perintah) {
            try {
                Artisan::call($perintah);
            } catch (Throwable) {
                // perintah bisa tidak tersedia; tidak menggagalkan pemulihan
            }
        }
    }

    protected static function catat(string $pesan): void
    {
        Log::info('[Backup] '.$pesan, ['user' => Auth::id()]);

        if (function_exists('activity')) {
            try {
                activity('backup')->causedBy(Auth::user())->log($pesan);
            } catch (Throwable) {
                // tabel activity_log bisa sedang dipulihkan
            }
        }
    }

    public static function ukuranTerbaca(int $byte): string
    {
        return match (true) {
            $byte >= 1073741824 => number_format($byte / 1073741824, 2, ',', '.').' GB',
            $byte >= 1048576 => number_format($byte / 1048576, 1, ',', '.').' MB',
            $byte >= 1024 => number_format($byte / 1024, 0, ',', '.').' KB',
            default => $byte.' B',
        };
    }
}
