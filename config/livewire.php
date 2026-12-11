<?php

/*
 * Hanya bagian yang diubah dari bawaan Livewire.
 * Kunci lain tetap memakai nilai bawaan paket.
 *
 * temporary_file_upload dinaikkan agar berkas backup (.zip/.sql)
 * yang besar bisa diunggah di menu Backup & Restore.
 * Batas PHP (upload_max_filesize, post_max_size) di hosting
 * juga harus cukup besar.
 */

return [

    'temporary_file_upload' => [
        'disk' => null,
        // 2048 MB (dalam kilobyte)
        'rules' => ['required', 'file', 'max:2097152'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        // menit
        'max_upload_time' => 120,
        'cleanup' => true,
    ],

];
