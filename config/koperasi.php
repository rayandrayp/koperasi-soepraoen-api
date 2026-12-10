<?php

return [

    /*
    | Zona waktu operasional toko. Database dan API memakai UTC; zona ini
    | dipakai untuk batas hari (nomor dokumen harian, filter tanggal).
    */
    'timezone' => 'Asia/Jakarta',

    /*
    | Identitas toko yang dicetak di struk.
    */
    'store' => [
        'cooperative_name' => env('STORE_COOPERATIVE_NAME', 'Koperasi Soepraoen'),
        'name' => env('STORE_NAME', 'Toko Koperasi'),
        'address' => env('STORE_ADDRESS', ''),
        'phone' => env('STORE_PHONE', ''),
    ],

    /*
    | Aturan kasir. Diskon di atas batas persen (dari subtotal) butuh otorisasi admin.
    | Retur hanya dalam sekian hari sejak transaksi.
    */
    'pos' => [
        'max_discount_percent' => (int) env('POS_MAX_DISCOUNT_PERCENT', 10),
        'return_days' => (int) env('POS_RETURN_DAYS', 7),
        'max_held_carts' => 10,
    ],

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
