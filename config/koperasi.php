<?php

return [

    /*
    | Zona waktu operasional toko. Database dan API memakai UTC; zona ini
    | dipakai untuk batas hari (nomor dokumen harian, filter tanggal).
    */
    'timezone' => 'Asia/Jakarta',

    /*
    | Identitas koperasi yang dicetak di struk dan kop laporan.
    */
    'store' => [
        'cooperative_name' => env('STORE_COOPERATIVE_NAME', 'Koperasi Soepraoen'),
        'name' => env('STORE_NAME', 'Toko Koperasi'),
        'address' => env('STORE_ADDRESS', ''),
        'phone' => env('STORE_PHONE', ''),
        'email' => env('STORE_EMAIL', ''),
    ],

    /*
    | Login gagal per IP dalam 10 menit. Longgar, karena seluruh RS bisa keluar lewat satu IP publik.
    */
    'login_failures_per_ip' => (int) env('LOGIN_FAILURES_PER_IP', 60),

    /*
    | Masa berlaku password sementara anggota. Pemegang slip yang belum dipakai bisa masuk
    | dan membuat PIN saldo, jadi slip tidak boleh berlaku selamanya.
    */
    'member_password_days' => (int) env('MEMBER_PASSWORD_DAYS', 30),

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
    | Simpan pinjam (terpisah dari saldo belanja). Angka di sini dapat berubah lewat .env;
    | pinjaman menyalin bunga dan biaya admin saat diajukan, sehingga perubahan aturan tidak
    | mengubah pinjaman yang sudah ada. Persen ditulis dalam basis poin (100 = 1%).
    |
    | - principal_amount: simpanan pokok yang dicatat saat anggota baru didaftarkan (0 = tidak dicatat).
    | - mandatory_monthly: simpanan wajib per bulan (dipotong dari gaji).
    | - interest_rate_bp: bunga flat per bulan dari pokok pinjaman.
    | - admin_fee_bp: biaya administrasi, dipotong saat pencairan.
    | - plafon = min(plafon_max, max(plafon_base, total simpanan × plafon_multiplier dibulatkan ke bawah ke
    |   plafon_rounding)). plafon_base berlaku untuk semua anggota aktif termasuk yang simpanannya 0 (AR-18);
    |   nilai di bawah min_amount dianggap min_amount.
    | - principal_rounding: pokok angsuran per bulan dibulatkan ke atas ke kelipatan ini; selisihnya
    |   masuk ke angsuran terakhir.
    | - early_payoff_interest_months: pelunasan dipercepat = sisa pokok + bunga tunggakan + bunga
    |   sekian angsuran berikutnya (mulai periode pertama yang belum lewat dan belum diposting);
    |   bunga sisanya tidak ditagih.
    | - posting_start_period: periode (YYYY-MM) potong gaji simpan pinjam pertama yang diposting lewat
    |   sistem. Sesudahnya posting harus berurutan. Kosong = bulan berjalan saat posting pertama.
    */
    'savings_loan' => [
        'principal_amount' => (int) env('SAVINGS_PRINCIPAL_AMOUNT', 100000),
        'mandatory_monthly' => (int) env('SAVINGS_MANDATORY_MONTHLY', 50000),
        'interest_rate_bp' => (int) env('LOAN_INTEREST_RATE_BP', 100),
        'admin_fee_bp' => (int) env('LOAN_ADMIN_FEE_BP', 100),
        'tenors' => array_map('intval', explode(',', (string) env('LOAN_TENORS', '6,12,18,24,36'))),
        'min_amount' => (int) env('LOAN_MIN_AMOUNT', 500000),
        'plafon_base' => (int) env('LOAN_PLAFON_BASE', 500000),
        'plafon_multiplier' => (int) env('LOAN_PLAFON_MULTIPLIER', 5),
        'plafon_max' => (int) env('LOAN_PLAFON_MAX', 25000000),
        'plafon_rounding' => (int) env('LOAN_PLAFON_ROUNDING', 100000),
        'principal_rounding' => (int) env('LOAN_PRINCIPAL_ROUNDING', 100),
        'early_payoff_interest_months' => (int) env('LOAN_EARLY_PAYOFF_INTEREST_MONTHS', 1),
        'posting_start_period' => env('SAVINGS_LOAN_POSTING_START'),
    ],

    /*
    | Kredit belanja potong gaji (docs/RENCANA-KREDIT-BELANJA.md). Terpisah dari saldo belanja dan pinjaman.
    | Kredit menyalin persen jasa saat dibuat, sehingga perubahan aturan tidak mengubah kredit yang sudah ada.
    |
    | - default_limit: batas kredit anggota yang pangkatnya belum diberi batas dan tidak punya batas khusus
    |   (0 = tidak boleh kredit).
    | - tenors: pilihan tenor (bulan) yang dipilih anggota saat menyetujui kredit.
    | - service_rate_bp: jasa flat per bulan dari pokok (basis poin, 100 = 1%). Pokok angsuran dibulatkan seperti
    |   pinjaman (savings_loan.principal_rounding).
    */
    'store_credit' => [
        'default_limit' => (int) env('STORE_CREDIT_DEFAULT_LIMIT', 0),
        'tenors' => array_map('intval', explode(',', (string) env('STORE_CREDIT_TENORS', '1,2,3'))),
        'service_rate_bp' => (int) env('STORE_CREDIT_SERVICE_RATE_BP', 0),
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

    // Batas baris satu unduhan CSV/Excel; lebih dari ini diminta mempersempit filter.
    'export_max_rows' => (int) env('EXPORT_MAX_ROWS', 50000),

    /*
    | Unduhan laporan Excel/PDF (gaya PUSKOPAD). Kop memakai identitas `store` di atas.
    | - pdf_max_rows: batas baris PDF (PDF dirender di server; data besar sebaiknya Excel).
    | - logo_path: logo PNG/JPEG di kop PDF, relatif terhadap storage/app; kosong atau tidak ada = tanpa logo.
    | - city: kota di atas tanda tangan ("Malang, 18 Desember 2026"); kosong = tanpa kota.
    | - signer_title / signer_name: penanda tangan laporan toko; nama kosong = "( ...... )" untuk diisi tangan.
    | - approver_title: penanda tangan laporan di luar toko dan jabatan blok "Mengetahui".
    */
    'export' => [
        'pdf_max_rows' => (int) env('EXPORT_PDF_MAX_ROWS', 1000),
        'logo_path' => env('EXPORT_LOGO_PATH', ''),
        'city' => env('EXPORT_CITY', ''),
        'signer_title' => env('EXPORT_SIGNER_TITLE', 'Kalak Toko'),
        'signer_name' => env('EXPORT_SIGNER_NAME', ''),
        'approver_title' => env('EXPORT_APPROVER_TITLE', 'Pengurus Koperasi'),
    ],

    /*
    | Lingkungan untuk integrasi PUSKOPAD (docs/RENCANA-BRIDGING.md). `sandbox` = instans dev berisi data sintetis,
    | `production` = data koperasi. Di APP_ENV=production nilai selain `production` membuat API menolak melayani
    | (ProductionGuard), sehingga instans dev tidak bisa tanpa sengaja dijalankan sebagai prod atau sebaliknya.
    | - enabled: saklar API bridging; false = semua rute /api/bridging/v1 menjawab 503 (insiden, tanpa deploy).
    | - rate_per_minute: batas permintaan per klien, dan batas panggilan yang ditolak per IP.
    | - log_keep_days: log akses lebih tua dari ini dihapus `bridging:prune-logs` (terjadwal harian).
    | - token_ttl_days: masa berlaku bawaan token baru.
    */
    'bridging' => [
        'environment' => env('BRIDGING_ENVIRONMENT', 'sandbox'),
        'enabled' => (bool) env('BRIDGING_ENABLED', false),
        'rate_per_minute' => (int) env('BRIDGING_RATE_PER_MINUTE', 60),
        'log_keep_days' => (int) env('BRIDGING_LOG_KEEP_DAYS', 365),
        'token_ttl_days' => (int) env('BRIDGING_TOKEN_TTL_DAYS', 365),
    ],

    // Dokumentasi API bridging (/docs/bridging) di luar APP_ENV=local, mis. instans dev. Ditolak di production.
    'api_docs_enabled' => (bool) env('SCRAMBLE_DOCS_ENABLED', false),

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
