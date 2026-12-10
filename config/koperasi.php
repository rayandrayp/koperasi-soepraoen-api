<?php

return [

    /*
    | Zona waktu operasional toko. Database dan API memakai UTC; zona ini
    | dipakai untuk batas hari (nomor dokumen harian, filter tanggal).
    */
    'timezone' => 'Asia/Jakarta',

    /*
    | Akun admin pertama yang dibuat oleh AdminAwalSeeder. Password wajib
    | diisi lewat .env; seeder menolak berjalan bila kosong.
    */
    'admin_awal' => [
        'username' => env('ADMIN_USERNAME', 'admin'),
        'name' => env('ADMIN_NAME', 'Administrator'),
        'password' => env('ADMIN_PASSWORD'),
    ],

];
