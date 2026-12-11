<x-filament-panels::page>
    <x-filament::section icon="heroicon-o-shield-check" icon-color="primary" compact>
        <x-slot name="heading">Tentang backup</x-slot>

        <div style="font-size:.875rem;line-height:1.6">
            <ul style="margin:0;padding-left:1.1rem;list-style:disc">
                <li><strong>Database (.sql)</strong> berisi seluruh tabel: aset, peminjaman, pengguna, pengaturan, dan lainnya.</li>
                <li><strong>Lengkap (.zip)</strong> berisi database ditambah berkas unggahan (foto aset, dokumen, logo). Kode aplikasi bisa disertakan, tanpa <code>.env</code> dan <code>vendor</code>.</li>
                <li>Nama berkas memakai tanggal dan jam pembuatan, misalnya <code>simaspra-lengkap-2026-12-11_110215.zip</code>.</li>
                <li>Sistem menyimpan {{ \App\Services\BackupService::MAKS_SIMPAN }} backup terakhir. Yang lebih lama terhapus otomatis, jadi unduh dan simpan salinan di tempat lain secara berkala.</li>
                <li>Pemulihan mengganti seluruh isi database. Sebelum memulihkan, sistem otomatis membuat backup database saat ini.</li>
            </ul>
        </div>
    </x-filament::section>

    {{ $this->table }}
</x-filament-panels::page>
