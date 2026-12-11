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
    | Saldo anggota. PIN dikunci sementara setelah sekian kali salah. Kode bayar dan
    | QR tagihan berlaku singkat; tebusan kode / persetujuan tagihan harus difinalisasi
    | kasir dalam claim_ttl_seconds.
    */
    'wallet' => [
        'pin_max_attempts' => 5,
        'pin_lock_minutes' => (int) env('WALLET_PIN_LOCK_MINUTES', 15),
        'pay_token_ttl_seconds' => (int) env('WALLET_PAY_TOKEN_TTL_SECONDS', 60),
        'pos_bill_ttl_seconds' => (int) env('WALLET_POS_BILL_TTL_SECONDS', 300),
        'claim_ttl_seconds' => (int) env('WALLET_CLAIM_TTL_SECONDS', 300),
    ],

    /*
    | Pesanan online (ambil di toko). Pesanan menunggu pembayaran menahan stok selama sekian menit
    | (QRIS dan bayar di toko berbeda). Jam toko hanya ditampilkan di aplikasi.
    */
    'orders' => [
        'qris_reservation_minutes' => (int) env('ORDER_QRIS_RESERVATION_MINUTES', 30),
        'pay_at_store_reservation_minutes' => (int) env('ORDER_PAY_AT_STORE_RESERVATION_MINUTES', 120),
        'max_lines' => 50,
        'store_hours' => [
            'open' => env('STORE_OPEN_AT', '07:00'),
            'close' => env('STORE_CLOSE_AT', '20:00'),
        ],
    ],

    /*
    | Payment gateway untuk QRIS. Driver `fake` hanya untuk pengembangan lokal dan test
    | (ditolak di production). QRIS berlaku qris_ttl_seconds; status ditanyakan ulang ke
    | gateway paling sering sekali per sync_interval_seconds saat kasir memantau.
    */
    'payments' => [
        'gateway' => env('PAYMENT_GATEWAY', 'fake'),
        'qris_ttl_seconds' => (int) env('QRIS_TTL_SECONDS', 900),
        'sync_interval_seconds' => 3,
        'midtrans' => [
            'server_key' => env('MIDTRANS_SERVER_KEY'),
            'is_production' => (bool) env('MIDTRANS_IS_PRODUCTION', false),
            'qris_acquirer' => env('MIDTRANS_QRIS_ACQUIRER', 'gopay'),
        ],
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

    // Batas baris satu unduhan CSV; lebih dari ini diminta mempersempit filter.
    'export_max_rows' => (int) env('EXPORT_MAX_ROWS', 50000),

    // Password semua akun DemoSeeder (lokal/staging saja; seeder ditolak di production).
    'demo_password' => env('DEMO_PASSWORD', 'demo12345'),

    /*
    | Backup database harian (mysqldump + gzip). Server butuh klien mysqldump/mysql. Verifikasi
    | memulihkan backup ke database sementara (butuh hak CREATE/DROP DATABASE).
    */
    'backup' => [
        'path' => env('BACKUP_PATH') ?: storage_path('app/backups'),
        'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),
        'mysqldump' => env('BACKUP_MYSQLDUMP_PATH', 'mysqldump'),
        'mysql' => env('BACKUP_MYSQL_PATH', 'mysql'),
        'verify_database' => env('BACKUP_VERIFY_DATABASE', 'koperasi_restore_check'),
        // Health check menandai backup `stale` bila backup terakhir lebih tua dari ini.
        'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 26),
    ],
];
