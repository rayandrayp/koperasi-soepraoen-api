# Asumsi dan Keputusan (Backend)

Catatan asumsi dan keputusan untuk repo API. Catatan prototype frontend dipindahkan ke `docs/referensi/ASUMSI-prototype.md` dan **tidak berlaku** untuk backend bila bertentangan dengan `docs/spec.md` (contoh: top-up tunai ada di prototype, tetapi dilarang di backend).

## Struktur dokumen (2026-12-10)
- `docs/spec.md` = spesifikasi backend (sebelumnya `docs/produksi/PROMPT_BACKEND_TAHAP1.md`).
- Spesifikasi dan asumsi prototype, serta prompt frontend, dipindahkan ke `docs/referensi/` sebagai rujukan perilaku saja.
- `claude.md` diganti nama menjadi `CLAUDE.md`.

## Milestone 0 (disetujui pemilik proyek, 2026-12-10)
- **Laravel 13.46** dengan **PHP 8.3**.
- **Database: MySQL 8.4 LTS** untuk CI dan produksi.
  - Mesin pengembangan saat ini hanya punya MySQL 9.1 dan MariaDB 11.5 (WAMP). Pengembangan lokal memakai MySQL 9.1, sedangkan CI memakai 8.4 sebagai acuan.
  - Hindari fitur yang hanya ada di MySQL 9.
- **Test memakai MySQL** (`koperasi_test`), bukan SQLite, karena test konkurensi pada M3/M4 butuh `lockForUpdate()`.
- **Dependensi yang disetujui:** `laravel/sanctum` (via `install:api`), `spatie/laravel-permission`, `dedoc/scramble`, `pestphp/pest`, `pestphp/pest-plugin-laravel`, `larastan/larastan`. Paket `laravel/pao` ikut dari skeleton Laravel 13; paket ini hanya merapikan keluaran test.
- **Larastan level 8.** Yang dianalisis: `app`, `bootstrap/app.php`, `database`, dan `routes`.
  - `tests` tidak dianalisis karena PHPStan tidak memahami `$this` di closure Pest tanpa plugin tambahan.
  - `config` tidak dianalisis karena isinya bawaan skeleton yang memakai `env()`.
- **Login:** satu endpoint `username` + `password` untuk semua peran. Username anggota = nomor anggota (mis. `SPR-0001`). Cara login kasir (PIN di perangkat POS) belum diputuskan; lihat keputusan terbuka #7 di spesifikasi.
- **Respons login:**
  - Kredensial salah dan username tidak dikenal memberi respons yang sama: 401 `INVALID_CREDENTIALS`.
  - Akun nonaktif mendapat 403 `ACCOUNT_INACTIVE`, tetapi hanya bila passwordnya benar.
  - Login dibatasi 5 percobaan per menit per kombinasi username + IP. Batas tambahan: lihat "Keamanan login".
- **Token API (personal access token) tidak dibuat.** Migrasinya dihapus. Spesifikasi menyiapkannya nanti untuk aplikasi mobile.
- **Tabel `password_reset_tokens` dihapus.** Belum ada reset password lewat email; reset akan dilakukan admin.
- **Kode error tambahan** di luar daftar spesifikasi:
  - Kode umum: `VALIDATION_FAILED`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `CSRF_TOKEN_MISMATCH`, `TOO_MANY_REQUESTS`, `SERVICE_UNAVAILABLE`, `HTTP_ERROR`, `SERVER_ERROR`.
  - Kode auth: `INVALID_CREDENTIALS`, `ACCOUNT_INACTIVE`.
- **Error 500** tidak menampilkan detail bila `APP_DEBUG=false`.
- **Audit log** memakai tabel dan service sendiri (`App\Services\AuditLogger`), tanpa paket tambahan.
  - Barisnya tidak dapat diubah atau dihapus lewat model.
  - Kunci di tingkat database (trigger) belum dibuat; akan ditinjau bersama ledger di M4.
  - Proses sistem tercatat dengan `user_id` kosong.
- **Admin pertama** dibuat oleh seeder dari `ADMIN_USERNAME`, `ADMIN_NAME`, dan `ADMIN_PASSWORD`. Seeder menolak berjalan bila password kosong.
- **Health check** (`GET /api/v1/health`) dimajukan dari M8 ke M0 sebagai uji asap. Route `/up` bawaan Laravel dihapus agar tidak ada dua endpoint health.
- **Server di `openapi.json`** selalu diekspor dengan `APP_URL=http://localhost:8000` (`composer openapi`), supaya hasil ekspor sama di semua mesin dan CI.
- **Frontend tidak ada di repo ini.** File Vite, `package.json`, dan halaman `welcome` dari skeleton dihapus. Laravel tidak menyajikan halaman web selain `/sanctum/csrf-cookie` dan `/docs/api` (lokal).
- **Nama cookie sesi:** `koperasi_session`.

## Milestone 1 — anggota, produk, impor (disetujui pemilik proyek, 2026-12-10)

Keputusan yang disetujui:
- **Tabel `stock_movements` dimajukan ke M1**, hanya untuk tipe `opening_stock` dari impor. Tipe lain menyusul di M2/M3. `products.stock_on_hand` adalah cache yang hanya diubah oleh `App\Services\StockLedger`; stok tidak boleh negatif (`STOCK_INSUFFICIENT`).
- **Impor hanya CSV.** Tidak ada dependensi xlsx; admin menyimpan dari Excel sebagai CSV.
- **Akun anggota baru** mendapat password sementara acak (10 karakter) yang ditampilkan sekali di respons, lalu wajib diganti saat login pertama (`must_change_password`).
- **Impor anggota masuk M1.**
- **Unit kerja** adalah tabel master yang dikelola admin.
- **SKU wajib dan unik.**

Keputusan tambahan saat implementasi:
- **Penyimpangan dari rencana: anggota hasil impor tidak diberi password.** Hash bcrypt untuk 1.000 baris terlalu lambat dalam satu permintaan. Akun dibuat dengan `password = NULL` dan tidak dapat login sampai admin memakai reset password (`account.has_password` di respons anggota menunjukkan statusnya).
- **Nomor anggota** `SPR-` + minimal 4 digit, diambil dari tabel `sequences` dengan kunci baris. Baris urutan dibuat lewat migration, karena membuatnya saat pertama dipakai memicu deadlock MySQL (terbukti oleh test konkurensi). Impor dengan nomor eksplisit menaikkan urutan ke nomor tertinggi di berkas, sehingga nomor otomatis berikutnya tidak bentrok. Celah nomor (mis. `SPR-0008`–`SPR-0049`) dibiarkan.
- **Username anggota = nomor anggota**, tidak dapat diubah. Nama akun mengikuti nama anggota.
- **Menonaktifkan anggota** menonaktifkan akunnya dan menghapus sesi database miliknya (berlaku bila `SESSION_DRIVER=database`).
- **Kategori, satuan, dan unit kerja yang belum ada dibuat otomatis saat impor**; yang nonaktif ditolak.
- **Impor produk hanya membuat produk baru.** SKU atau barcode yang sudah ada ditolak; perubahan harga massal belum didukung.
- **Commit memvalidasi ulang.** Bila baris yang valid saat pratinjau kini tidak valid (mis. SKU sudah dibuat orang lain), commit ditolak dengan `IMPORT_STALE` (409) dan tidak ada yang disimpan; admin mengunggah ulang. Baris yang sejak awal tidak valid dilewati.
- **`POST /products` tidak menetapkan stok awal.** Stok awal hanya lewat impor; penyesuaian stok menyusul di milestone stok.
- **Lookup barcode mengembalikan produk nonaktif** beserta `is_active`, agar kasir mendapat pesan yang jelas; penolakan penjualan produk nonaktif diatur di POS (M3).
- **Pencarian produk** (`q`): nama mengandung teks, awalan SKU, atau barcode tepat. Test memastikan di bawah 200 ms untuk 10.000 produk di MySQL lokal.
- **Foto produk** satu per produk, JPG/PNG/WebP maksimal 2 MB, di disk `public`. Mengganti foto menghapus berkas lama.
- **Tidak ada hapus** untuk master data, anggota, dan produk; dinonaktifkan dengan `is_active`/status.
- **Perubahan harga produk, barcode, status anggota, reset password, dan commit impor** dicatat di audit log.
- **Pesan validasi berbahasa Indonesia** ditulis sendiri di `lang/id/validation.php` untuk aturan yang dipakai, tanpa paket tambahan.
- **Kasir** dapat membaca produk dan master data; tidak dapat mengubah. Anggota hanya dapat melihat data anggotanya sendiri.

## Milestone 2 — stok (disetujui pemilik proyek, 2026-12-10)

Keputusan yang disetujui:
- **Tidak ada barang curah** (keputusan terbuka #4). Jumlah stok selalu bilangan bulat.
- **Stok tidak boleh negatif** (keputusan terbuka #5). Semua mutasi yang membuat stok negatif ditolak dengan `STOCK_INSUFFICIENT`.
- **Harga beli produk = harga beli terakhir.** Setiap pembelian dengan `unit_cost` berbeda memperbarui `products.purchase_price` dan mencatat `product.price_changed` di audit log. Laba kotor nanti memakai snapshot harga beli di `sale_items` (M3).
- **Hutang ke supplier tidak dicatat.** Pembelian hanya mencatat barang masuk, nomor faktur, dan total.
- **Pembelian langsung final.**
  - Tidak bisa diedit; koreksi lewat void yang membuat mutasi pembalik bertipe `purchase_void` (tipe tambahan di luar daftar spesifikasi).
  - Void ditolak dengan `STOCK_INSUFFICIENT` bila stok sudah terpakai. Harga beli produk tidak dikembalikan saat void.
- **Opname menerapkan selisih, bukan hitungan.** Stok sistem disimpan saat hitungan diisi; saat konfirmasi yang diterapkan adalah `hitungan − stok sistem saat dihitung`. Penjualan setelah barang dihitung tetap tercatat.

Keputusan tambahan saat implementasi:
- **Nomor dokumen harian** `PB-YYYYMMDD-0001` (pembelian) dan `OPN-YYYYMMDD-0001` (opname).
  - Hari mengikuti `config('koperasi.timezone')` = Asia/Jakarta.
  - Baris urutan harian dibuat di luar transaksi (`NumberSequence::daily`), baru dikunci di dalamnya, untuk menghindari deadlock. Pola ini dipakai lagi untuk nomor struk di M3.
- **Tanggal dari klien** (`purchased_on`, filter `from`/`to`) berarti tanggal di zona waktu toko. Batas "tidak boleh di masa depan" memakai tanggal WIB.
- **Harga beli satuan di pembelian minimal Rp 1.** Barang bonus (gratis) dicatat lewat penyesuaian stok, agar harga beli produk tidak menjadi 0.
- **Satu produk hanya satu baris per pembelian dan per opname.**
- **Penyesuaian stok** punya kategori alasan (`damaged`, `expired`, `lost`, `correction`, `other`) dan keterangan wajib. Penyesuaian disimpan di tabel `stock_adjustments` sebagai dokumen sumber mutasi.
- **Opname tidak memuat daftar produk otomatis.** Admin mengisi hitungan per produk (maks. 500 per permintaan); mengisi ulang menimpa hitungan lama, `null` menghapus produk dari opname.
- **Konfirmasi opname atomik:** bila satu selisih membuat stok negatif, seluruh konfirmasi ditolak dan opname tetap `draft`.
- **Kunci baris:** layanan stok mengunci baris produk lebih dulu (berurutan id) sebelum menulis baris lain yang merujuk produk. Insert dengan foreign key ke produk mengambil shared lock, dan menaikkannya ke exclusive lock memicu deadlock (terbukti oleh test konkurensi).
- **`stock_available`** di respons produk untuk sementara sama dengan `stock_on_hand`; pengurangan reservasi pesanan online mulai M6.
- **Stok menipis** = stok minimum > 0 dan stok ≤ stok minimum. Produk dengan stok minimum 0 tidak pernah dianggap menipis.
- **`php artisan stock:check`** membandingkan `stock_on_hand` dengan jumlah mutasi dan keluar dengan kode gagal bila ada selisih. Hanya membaca; tidak memperbaiki apa pun.
- **Referensi mutasi** memakai nama pendek (`import_batch`, `purchase`, `stock_adjustment`, `stocktake`) lewat morph map Laravel. Kelas lain di audit log tetap memakai nama kelas.
- **Supplier, pembelian, kartu stok, penyesuaian, dan opname khusus admin.** Kasir hanya membaca produk.

## Milestone 3 — kasir (disetujui pemilik proyek, 2026-12-11)

Keputusan yang disetujui:
- **Login kasir** (keputusan terbuka #7): username + password yang sudah ada. PIN kasir per perangkat tidak dibuat.
- **Batas diskon tanpa otorisasi** (keputusan terbuka #11): 10% dari subtotal, diatur `POS_MAX_DISCOUNT_PERCENT`. Diskon tepat di batas tidak butuh otorisasi.
- **Otorisasi supervisor:** username + password admin dikirim bersama permintaan (`supervisor`). Bila pemrosesnya admin, otorisasi terpenuhi otomatis. PIN anggota tidak pernah diminta di endpoint kasir.
- **M3 hanya tunai.** Tabel `sale_payments` sudah menampung `wallet` dan `qris`; penjualan langsung `completed`. Status menunggu bayar QRIS diputuskan di M5.
- **Diskon hanya per transaksi** (nominal atau persen). Persen dibulatkan ke bawah ke rupiah. Diskon dibagi ke item secara proporsional (dibulatkan ke bawah, sisa rupiah ke baris dengan pecahan terbesar) dan disimpan di snapshot item.
- **Void dan retur hanya untuk seluruh transaksi.** Retur sebagian ditunda.
  - Void: hanya selama shift penjualan masih terbuka; tunai keluar dari shift penjualan itu.
  - Retur: dalam 7 hari (`POS_RETURN_DAYS`); tunai keluar dari shift terbuka milik pemroses, sehingga pemroses retur harus punya shift terbuka.
- **Kas seharusnya** = kas awal + tunai masuk dari penjualan shift itu − tunai keluar untuk void/retur yang diproses di shift itu. Penjualan yang di-void di shift yang sama saling meniadakan.
- **Kasir dan admin bisa berjualan,** masing-masing dengan shiftnya. Admin boleh menutup shift kasir lain yang ditinggal; setiap penutupan shift tercatat di audit log (`shift.closed`, dengan penanda `closed_by_other`).
- **Produk nonaktif tidak bisa dijual;** stok tetap tidak boleh negatif.
- **Keranjang tertahan** disimpan di server, maks. 10 per kasir, hanya produk + jumlah + diskon. Harga dihitung ulang saat dilanjutkan. Semua keranjang di shift itu dihapus saat shift ditutup.
- **Identitas toko di struk** dari `.env` (`STORE_*`).

Keputusan tambahan saat implementasi:
- **`Idempotency-Key` wajib** untuk `POST /sales`, `/void`, dan `/return` (8–100 karakter). Key berlaku per pengguna.
  - Penjualan: key sama + isi sama → penjualan lama dikembalikan (200, header `Idempotent-Replayed: true`); key sama + isi berbeda → `IDEMPOTENCY_KEY_REUSED` (422). Isi dibandingkan lewat sidik SHA-256 item, diskon, dan pembayaran.
  - Void/retur: pengulangan oleh pengguna yang sama dengan key dan jenis sama mengembalikan hasil lama; selain itu `SALE_ALREADY_REVERSED` (409).
- **Sumber penjualan** bernilai `kasir` sesuai spesifikasi (rencana sempat menyebut `pos`).
- **Kasir boleh melihat semua penjualan,** bukan hanya miliknya, karena retur bisa untuk transaksi kasir lain. Kasir hanya bisa meminta void penjualannya sendiri. Shift tetap privat: kasir hanya melihat shift miliknya.
- **Retur tetap boleh walau shift penjualan masih terbuka;** uangnya tetap keluar dari shift pemroses.
- **Snapshot item** menyimpan SKU, nama, satuan, harga jual, harga beli, jumlah, diskon teralokasi, dan total. Barcode yang dipindai tidak disimpan (rencana sempat menyebutnya); kasir mengirim `product_id`.
- **Batas satu transaksi:** maks. 100 baris, 9.999 per baris, subtotal maks. Rp 1 miliar. Batas subtotal menjaga perkalian alokasi diskon tetap dalam bilangan bulat 64-bit.
- **Satu tabel `sale_reversals`** untuk void dan retur (spesifikasi menyebut `sale_voids`/`sale_returns`), maksimal satu per penjualan. Mutasi stok pembaliknya bertipe `sale_return_in` dengan referensi `sale_reversal`.
- **Kegagalan otorisasi admin** dicatat di audit log (`supervisor.auth_failed`, tanpa password) dan dibatasi 5 kali per menit per pemohon (`TOO_MANY_REQUESTS`, 429). Diskon yang diotorisasi dicatat sebagai `sale.discount_authorized`; void/retur sebagai `sale.voided`/`sale.returned`.
- **Rate limit** 60 permintaan per menit per pengguna untuk membuat penjualan, void, dan retur.
- **Penguncian:** setiap penulisan yang memengaruhi kas shift mengunci baris shift lebih dulu, lalu penjualan, lalu produk berurutan id. Satu shift terbuka per pengguna dijaga kolom unik `open_user_id` (kolom terhitung).
- **Shift yang sudah ditutup** tidak bisa diubah (dijaga model dan CHECK). Penjualan, item, pembayaran, dan pembalikan tidak bisa diubah atau dihapus; satu-satunya perubahan penjualan adalah status `completed` → `voided`/`returned`.

## Milestone 4 — saldo anggota (disetujui pemilik proyek, 2026-12-11)

- **Saldo hanya untuk belanja.** Tidak ada top-up tunai, top-up online, atau penarikan. Saldo bertambah hanya lewat saldo awal (impor), top-up potong gaji (`topup_salary`, M7), refund void/retur, dan penyesuaian admin.
- **Saldo = jumlah `wallet_transactions`.** `wallets.balance` hanya cache yang diperbarui dalam transaksi yang sama oleh `WalletLedger`, dan tidak boleh negatif (dijaga kode dan CHECK). Mutasi tidak pernah diubah atau dihapus. `php artisan wallet:check` dan `GET /wallets/reconciliation` membandingkan keduanya.
- **Setiap anggota punya satu dompet,** dibuat otomatis saat anggota dibuat (migrasi mengisi dompet untuk anggota lama).
- **PIN 6 digit,** disimpan sebagai hash. PIN lemah ditolak (semua digit sama, atau berurutan naik/turun). PIN pertama dibuat tanpa PIN lama; mengganti PIN wajib PIN lama.
- **5 kali PIN salah mengunci dompet 15 menit** (`WALLET_PIN_LOCK_MINUTES`), tercatat di audit (`wallet.pin_locked`). Selama terkunci, PIN benar pun ditolak (`PIN_LOCKED`, 423). Hitungan salah direset setelah PIN benar. Admin bisa mereset PIN (`wallet.pin_reset`): PIN dikosongkan dan kunci dibuka.
- **Kasir tidak pernah memasukkan atau memverifikasi PIN anggota.** PIN diverifikasi di aplikasi anggota saat menampilkan kode bayar atau menyetujui QR tagihan.
- **Kode bayar:** 12 digit acak (`random_int`), berlaku 60 detik (`WALLET_PAY_TOKEN_TTL_SECONDS`), sekali pakai, unik selamanya. Membuat kode baru membatalkan kode aktif lama. Saat ditebus kasir, kode berstatus `claimed` selama 5 menit (`WALLET_CLAIM_TTL_SECONDS`) dan hanya bisa dipakai kasir dan shift itu. Kasir bisa membatalkan tebusan; saldo tidak berubah.
- **QR tagihan:** dibuat kasir dengan nominal, berlaku 5 menit (`WALLET_POS_BILL_TTL_SECONDS`). Tagihan menunggu sebelumnya milik kasir yang sama dibatalkan. Anggota memindai, melihat nama toko, kasir, nominal, dan saldo yang akan dipakai, lalu menyetujui dengan PIN. Persetujuan berlaku 5 menit.
- **Saldo dipotong hanya saat penjualan dibuat** (`POST /sales`), dalam transaksi yang sama dengan stok dan pembayaran. Saldo yang dipakai = min(saldo, tagihan) saat ditebus/disetujui. Nominal dari kasir (`amount_due`, nominal QR) hanya membatasi pemakaian saldo; penjualan tetap menghitung total di server, memeriksa jumlah pembayaran = total, nominal saldo = nominal yang ditebus/disetujui, dan saldo diperiksa ulang di bawah kunci. Bila saldo berkurang sebelum finalisasi, penjualan gagal `WALLET_INSUFFICIENT` (409) tanpa efek apa pun.
- **Maksimal satu pembayaran saldo per penjualan,** dengan tepat satu `pay_token_id` atau `pos_bill_id`. Sisanya dibayar tunai. Penjualan mencatat `member_id` anggota pemilik saldo.
- **Void/retur mengembalikan saldo** lewat mutasi `refund` (referensi `sale_reversal`); jumlahnya dicatat di `sale_reversals.wallet_refunded`. Refund tetap masuk walau anggota kini nonaktif.
- **Anggota nonaktif tidak bisa memakai saldo** (`MEMBER_INACTIVE`, 403). Aturan saldo anggota yang keluar (keputusan terbuka #8) belum diputuskan.
- **Kedaluwarsa dihitung saat dibaca** (`effectiveStatus()`), tanpa cron.
- **Penyesuaian admin:** positif atau negatif, wajib alasan (5–255 karakter) dan `Idempotency-Key`, tidak boleh membuat saldo negatif, tercatat di audit (`wallet.adjusted`, saldo lama dan baru).
- **Impor saldo awal:** kolom `no_anggota`, `saldo`, `tanggal_cutoff`. Commit wajib `control_total` dan ditolak `RECONCILIATION_MISMATCH` (422) bila ada satu saja baris bermasalah atau total berbeda (tidak ada commit sebagian). Satu anggota hanya sekali mendapat saldo awal (dijaga juga oleh indeks unik); saldo 0 dilewati. Koreksi sesudahnya lewat penyesuaian.
- **Rate limit:** endpoint yang memakai PIN 10 per menit per pengguna; tebus kode dan buat QR tagihan 30 per menit per pengguna.
- **Penguncian penjualan:** shift → kode bayar / QR tagihan → dompet → produk (urut id). Void/retur: shift → penjualan → dompet → produk.

Keputusan tambahan saat implementasi:
- **Kode bayar dan QR tagihan bukan referensi mutasi saldo;** mutasi `purchase` merujuk ke penjualan, dan `sale_payments` menyimpan `wallet_pay_token_id` atau `pos_bill_id`.
- **Kode QR tagihan** adalah 32 karakter heksadesimal acak; anggota mengaksesnya lewat `/me/pos-bills/{code}`. Tagihan yang sudah disetujui anggota lain tidak terlihat (404).

## Milestone 5 — payment gateway QRIS (disetujui pemilik proyek, 2026-12-11)

- **Gateway: Midtrans** (keputusan terbuka #2), memakai Core API (`/v2/charge` dengan `payment_type: qris`, `/v2/{order_id}/status`, `/v2/{order_id}/cancel`).
  - Panggilan memakai HTTP client bawaan Laravel, tanpa dependensi baru.
  - Implementasinya ada di balik interface `PaymentGateway`.
  - Driver `fake` dipakai untuk lokal dan test, dan ditolak bila `APP_ENV=production`.
- **QRIS kasir dibayar lebih dulu, penjualan dibuat sesudahnya** (pola sama dengan QR tagihan). Karena itu penjualan tidak punya status `pending`, dan stok, shift, void, serta laporan M3/M4 tidak berubah.
- **Pemakaian QRIS di penjualan.** Satu pembayaran QRIS hanya untuk satu penjualan (`sale_payments.payment_id` dan `payments.sale_id` unik). Syarat pemakaiannya:
  - nominalnya sama persis dengan pembayaran `qris`;
  - milik kasir dan shift yang membuat penjualan;
  - statusnya `paid`.
- **Void/retur penjualan QRIS mengembalikan porsi QRIS secara tunai** dari kas shift pemroses (`sale_reversals.qris_refunded_cash`), dan jumlahnya masuk `cash_out` serta kas seharusnya. Refund lewat gateway di luar cakupan.
- **QRIS untuk pesanan online disambungkan di M6.** Tabel `payments` sudah polimorfik (`payable`); di M5 isinya selalu shift kasir.
- **Status `paid` hanya dari gateway.**
  - Webhook diperiksa signature-nya, lalu statusnya dikonfirmasi ulang lewat `GET /v2/{order_id}/status`.
  - Status hanya maju dari `pending`.
  - Pelunasan yang datang setelah QRIS ditutup lokal (kedaluwarsa/dibatalkan) tetap dicatat `paid`, karena uang sudah diterima, dan dicatat di audit `payment.late_settlement`.
  - Bila nominal dari gateway berbeda, pembayaran menjadi `failed` dan dicatat di audit `payment.amount_mismatch`.

Keputusan tambahan saat implementasi:
- **Hal yang perlu diverifikasi di sandbox Midtrans sebelum produksi:**
  - Rumus signature diambil dari dokumentasi Midtrans: SHA-512(`order_id` + `status_code` + `gross_amount` + server key). Bagian dokumentasi yang memuat rumus ini tidak terbaca utuh saat pengecekan; ringkasannya menyebut kuncinya "SignatureSecretKey".
  - Respons charge QRIS di dokumentasi tidak memuat `qr_string`. Karena itu API mengembalikan `qr_url` (aksi `generate-qr-code`), dan `qr_string` hanya bila Midtrans mengirimkannya.
  - `custom_expiry` tidak dikirim karena belum terkonfirmasi berlaku untuk QRIS. Masa berlaku lokal (`QRIS_TTL_SECONDS`, default 15 menit) dijaga server; saat lewat, server membatalkan QRIS di gateway.
- **Baris `payments` dibuat dan di-commit sebelum memanggil gateway,** agar kunci shift tidak tertahan selama panggilan jaringan. Bila gateway gagal, pembayaran menjadi `failed` dan API memberi `PAYMENT_GATEWAY_ERROR` (502).
- **Polling kasir menyinkronkan status ke gateway** paling sering sekali per 3 detik per pembayaran. Dengan begitu status tetap bergerak walau webhook belum sampai (mis. di lokal tanpa URL publik). Gangguan gateway saat polling tidak menggagalkan respons.
- **Pembatalan yang ditolak gateway** (mis. pelanggan telanjur membayar) mengambil status terkini. Bila statusnya lunas, API memberi `QRIS_PAYMENT_PAID` (409) agar kasir memakai pembayaran itu.
- **Notifikasi dengan order tidak dikenal** dijawab 200 dan dicatat (`unknown_order`), agar tidak dikirim ulang terus. Bila konfirmasi ke gateway gagal, API memberi 502 supaya Midtrans mengirim ulang.
- **`order_id`** berformat `QRS-<ULID>`, sehingga tidak memakai urutan harian dan tidak bisa ditebak berurutan.
- **QRIS lunas yang belum dipakai penjualan** tampil di ringkasan shift (`qris_unallocated`) untuk ditindaklanjuti. Shift tetap bisa ditutup.
- **Penguncian penjualan:** shift → kode bayar / QR tagihan → dompet → pembayaran QRIS → produk.
- **Rate limit:** buat dan batalkan QRIS 30 per menit per pengguna; webhook 120 per menit per IP.
- **Kombinasi saldo + QRIS:** tebusan kode bayar hanya berlaku 5 menit, sedangkan QRIS bisa lebih lama dibayar. Karena itu frontend sebaiknya meminta kode bayar/QR tagihan **setelah** QRIS lunas.
- **Sidik `Idempotency-Key` penjualan** menyertakan `qris_payment_id` hanya bila terisi, agar sidik penjualan tunai/saldo lama tidak berubah.

## Milestone 6 — pesanan online (disetujui pemilik proyek, 2026-12-11)

- **Reservasi bukan mutasi stok (menyimpang dari spec §7.3).** Tipe mutasi `online_reservation` dan `reservation_release` tidak dipakai.
  - `stock_on_hand` tetap stok fisik.
  - Stok tersedia = stok fisik − jumlah `order_items` pada pesanan yang menahan stok: `paid`, `preparing`, `ready_for_pickup`, atau `pending_payment` yang `reservation_expires_at`-nya belum lewat.
  - Akibatnya reservasi yang lewat batas langsung lepas tanpa menunggu cron, dan stok fisik di buku mutasi hanya berubah saat barang benar-benar keluar (`sale_out` saat serah terima).
- **Batas reservasi:** QRIS 30 menit, bayar di toko 120 menit (`ORDER_QRIS_RESERVATION_MINUTES`, `ORDER_PAY_AT_STORE_RESERVATION_MINUTES`). Pesanan yang lewat batas menjadi `expired` tanpa sanksi. Pesanan yang sudah dibayar tidak pernah kedaluwarsa otomatis; admin membatalkannya dengan refund.
- **Bayar di toko:** kasir memanggil `POST /sales` dengan `order_id` dan `pickup_code`, tanpa `items`/`discount`.
  - Pembayaran bisa tunai, QRIS kasir, atau saldo. Kode bayar/QR tagihan saldo harus milik anggota pemesan (`PAY_CODE_NOT_OWNER`).
  - Pesanan langsung `paid` lalu `completed`; keduanya tercatat di riwayat.
  - Penjualannya bersumber `online` dan masuk shift kasir.
- **Pesanan prabayar (saldo/QRIS)** dicatat sebagai penjualan sumber `online` saat serah terima, dengan `cash_shift_id` kosong karena uangnya diterima saat checkout, bukan di laci kasir. Penjualan ini tidak bisa di-void (`VOID_NOT_ALLOWED`); koreksinya lewat retur.
- **Pembatalan:**
  - Anggota boleh membatalkan sebelum pesanan disiapkan, kecuali pesanan QRIS yang sudah dibayar.
  - Admin boleh membatalkan dengan alasan kapan pun sebelum selesai.
  - Saldo dikembalikan lewat transaksi `refund`.
  - QRIS yang sudah dibayar dikembalikan tunai dari shift terbuka admin (`orders.qris_refunded_cash`, `refund_cash_shift_id`); jumlahnya masuk `cash_out` shift (`summary.order_refunds_cash`).
  - Setiap pembatalan dicatat di audit `order.cancelled`.
- **Keranjang di sisi klien.** Saldo harus menutup seluruh total pesanan. Jam buka hanya tampilan. Pesanan online tanpa diskon.

Keputusan tambahan saat implementasi:
- **Transaksi yang memeriksa reservasi memakai READ COMMITTED** (checkout, penjualan kasir, bayar di toko, pelunasan QRIS pesanan). Setiap penambahan reservasi terjadi sambil memegang kunci produk. Setelah produk dikunci, hitungan reservasi harus membaca data yang sudah di-commit terbaru, bukan snapshot REPEATABLE READ yang diambil sebelum kunci didapat. Test konkurensi checkout vs. penjualan kasir menangkap oversell sebelum perubahan ini. Transaksi lain tetap REPEATABLE READ.
- **Nomor pesanan** `ORD-YYMMDDNNN` dari urutan harian, sesuai contoh di spec.
- **Kode ambil** 4 digit acak. Kode hanya tampil untuk anggota pemesan selama pesanan belum selesai/batal; staf harus memintanya saat serah terima.
- **Pesanan saldo** langsung `paid`; riwayatnya tidak memuat `pending_payment`.
- **QRIS pesanan** memakai tabel `payments` dengan `payable` = pesanan.
  - Berlaku sampai batas reservasi.
  - Tidak bisa dipakai sebagai QRIS kasir.
  - Bila gagal dibuat di gateway, pesanan langsung dibatalkan agar stok tidak tertahan.
- **Pelunasan QRIS yang terlambat:**
  - Bila pesanan baru lewat batas dan belum ditandai `expired`, pelunasan tetap diterima selama stoknya masih tersedia.
  - Selain itu, pesanan tidak berubah dan pelunasan dicatat di audit `order.late_payment` untuk ditindaklanjuti admin (dana sudah diterima).
- **`orders:expire` dijadwalkan tiap menit.** Perintah ini menyinkronkan QRIS lebih dulu (pembayaran di detik terakhir tetap diterima), lalu menandai `expired` dan membatalkan QRIS di gateway. Kebenaran stok tidak bergantung pada perintah ini.
- **Status `pending_payment` yang lewat batas** ditampilkan dan difilter sebagai `expired` walau belum ditandai cron.
- **Pembatalan pesanan QRIS yang belum dibayar** membatalkan QRIS di gateway lebih dulu. Bila ternyata sudah lunas, pesanan menjadi `paid` dan pembatalan anggota ditolak `ORDER_NOT_CANCELLABLE`.
- **Penguncian:** shift → pesanan → kode bayar / QR tagihan → dompet → pembayaran QRIS → produk. Pelunasan QRIS: pembayaran → pesanan → produk.
- **Rate limit checkout** 20 per menit per pengguna. Satu pesanan maksimal 50 baris dan 999 per item.
- **Mutasi saldo pesanan** merujuk ke pesanan (`reference_type = order`). Struk penjualan pesanan menampilkan sisa saldo dari mutasi tersebut.
- **Kategori katalog** hanya kategori aktif yang punya produk online aktif. Katalog tidak menampilkan harga beli dan stok fisik.

## Milestone 7 — top-up potong gaji (disetujui pemilik proyek, 2026-12-11)

- **Tabel khusus** `salary_topup_batches` dan `salary_topup_items`, terpisah dari `import_batches`, karena batch top-up punya periode, label, dan dana diterima. Pembaca CSV (`CsvReader`) dipakai ulang.
- **Periode dikunci di database.** Kolom generated `main_confirmed_period` berindeks unik: satu periode hanya punya satu batch utama terkonfirmasi, termasuk saat dua konfirmasi berjalan bersamaan.
- **Batch susulan:**
  - wajib berlabel;
  - hanya boleh setelah batch utama periode itu dikonfirmasi;
  - anggota yang sudah dikredit di periode itu ditandai bermasalah.
  - Indeks unik (`credited_period`, `member_id`) menjamin satu anggota hanya sekali dikredit per periode.
- **Peringatan, bukan baris bermasalah:** nama atau unit kerja di berkas berbeda dengan data anggota, dan nominal berbeda dengan `salary_deduction_amount`. Kunci pencocokan adalah nomor anggota.
- **Batas nominal per baris Rp 10.000.000.**
- **Satu draft aktif per periode dan jenis batch** (utama/susulan). Mengunggah ulang membatalkan draft lama.
- **Kelebihan dana** (dana diterima > total kredit) diperbolehkan; selisihnya ditampilkan (`surplus`) dan dicatat di audit. Dana kurang ditolak `RECONCILIATION_MISMATCH`.

Keputusan tambahan saat implementasi:
- **Baris bermasalah tidak diproses** (sesuai spec), berbeda dengan impor saldo awal yang wajib bersih. Batch tanpa baris valid ditolak `IMPORT_EMPTY`.
- **Konfirmasi memvalidasi ulang** baris valid. Bila anggota dinonaktifkan atau sudah dikredit batch lain sejak unggah, konfirmasi ditolak `IMPORT_STALE` dan tidak ada yang dikredit.
- **Idempotensi konfirmasi:**
  - key dan dana sama → batch yang sama (200, `Idempotent-Replayed: true`);
  - key sama dengan dana berbeda → `IDEMPOTENCY_KEY_REUSED`;
  - batch yang sudah dikonfirmasi dengan key lain → `IMPORT_ALREADY_COMMITTED`.
- **Konfirmasi mengubah status batch lebih dulu**, baru mengkredit saldo. Konfirmasi batch utama kedua untuk periode yang sama tertahan di indeks unik dan gagal `PERIOD_ALREADY_CONFIRMED` tanpa menyentuh saldo.
- **Batch terkonfirmasi tidak bisa dibatalkan;** koreksi lewat penyesuaian saldo admin.
- **Format periode di CSV:** `2026-12`, `12/2026`, atau `12-2026`.
- **Keterangan mutasi** "Top-up potong gaji Desember 2026", ditambah label untuk batch susulan. Mutasi merujuk ke batch (`reference_type = salary_topup_batch`).
- **Periode yang bisa dipilih** dihitung dari bulan berjalan di zona waktu toko: 2 bulan lalu s.d. bulan depan.
- **Test "tidak ada jalur top-up lain"** kini mengecualikan route `/salary-topups` dan memeriksa bahwa `topup_salary` hanya ditulis oleh `SalaryTopupService`.

## Milestone 8 — laporan, ekspor, backup, hardening (disetujui pemilik proyek, 2026-12-11)

- **Ekspor hanya CSV**, tanpa xlsx dan tanpa dependensi baru (diganti di kontrak 0.15.0: kini CSV, Excel, dan PDF):
  - UTF-8 dengan BOM agar terbaca rapi di Excel, pemisah koma, waktu WIB `Y-m-d H:i:s`.
  - Berisi seluruh hasil filter (tanpa paginasi), maksimal `EXPORT_MAX_ROWS` (default 50.000) baris.
  - Teks yang diawali `=`, `+`, `-`, `@`, tab, atau CR diberi awalan `'` untuk mencegah injeksi rumus spreadsheet. Angka negatif tetap angka.
- **Penjualan bersih** = transaksi `completed` pada tanggal `completed_at`-nya (WIB).
  - Transaksi yang di-void/diretur dikeluarkan dari tanggal aslinya dan ditampilkan terpisah (`voided`, `returned`).
  - Retur bersifat seluruh transaksi, sehingga tidak ada retur parsial yang perlu dikurangkan.
- **Laba kotor** = total item (setelah diskon) − `unit_cost` snapshot × qty. Harga beli yang berubah kemudian tidak mengubah laba transaksi lama.
- **Laporan dan dashboard khusus admin** (gate `viewReports`). Ekspor daftar yang sudah ada mengikuti hak akses daftarnya; mis. kasir tetap hanya melihat shift miliknya.
- **Rentang laporan:** `today`, `7d`, `30d`, `month` (bulan berjalan s.d. hari ini), atau `custom` maksimal 366 hari. Pengelompokan per tanggal memakai offset tetap zona toko (WIB tanpa DST).
- **Kanal penjualan:** per kasir untuk sumber `kasir`; semua pesanan online yang selesai digabung sebagai kanal `online`.
- **Per metode bayar:** jumlah dari `sale_payments`. Transaksi campuran dihitung di setiap metode yang dipakainya, sehingga jumlah transaksi per metode bisa melebihi total transaksi.
- **Nilai persediaan** = harga beli saat ini × stok fisik. Stok tersedia (dikurangi reservasi pesanan online) ditampilkan terpisah.
  - Dasar nilai ini dicantumkan di laporan (`valuation` di JSON, kolom `dasar_nilai` di CSV) beserta waktu laporan dibuat. Alasannya, laporan stok sistem lama tidak menyebut metode penilaiannya sehingga angkanya tidak bisa ditelusuri (ditambahkan 2026-12-11 setelah evaluasi laporan sistem lama).
- **Laporan saldo:** saldo saat ini dan total masuk/keluar mutasi dalam rentang, per anggota.
- **Rekonsiliasi saldo** tetap lewat endpoint M4 (`/wallets/reconciliation`), tidak diduplikasi di `/reports`.
- **Batas laju laporan:** 30 permintaan/menit per pengguna untuk semua endpoint `/reports`.
- **Backup** memakai perintah sendiri (`backup:database`), tidak memakai spatie/laravel-backup:
  - `mysqldump --single-transaction` lalu gzip ke `BACKUP_PATH` (default `storage/app/backups`).
  - Retensi `BACKUP_KEEP_DAYS` (default 14); backup terbaru tidak pernah dihapus.
  - Dijadwalkan setiap hari pukul 01.00 WIB. Kata sandi database dikirim lewat `MYSQL_PWD`, bukan argumen.
  - Gagal → kode keluar ≠ 0 dan log `error`.
- **Verifikasi restore** (`backup:verify`, terjadwal Minggu 02.00 WIB):
  - memulihkan backup ke database sementara `BACKUP_VERIFY_DATABASE`, yang tidak boleh sama dengan database aplikasi;
  - memeriksa tabel inti ada, stok produk = jumlah mutasi stok, saldo dompet = jumlah mutasi saldo, dan jumlah migrasi;
  - database sementara selalu dihapus setelahnya;
  - butuh user database dengan hak `CREATE`/`DROP` pada database sementara itu.
- **Salinan off-site belum dibuat.** `docs/DEPLOYMENT.md` menyarankan rclone/rsync dari `BACKUP_PATH` ke penyimpanan lain.
- **Health check** menambahkan `backup`: `ok`, `stale` (lebih tua dari `BACKUP_MAX_AGE_HOURS`, default 26), atau `missing`. Status tetap `ok` selama database hidup, agar load balancer tidak mematikan aplikasi hanya karena backup.
- **Hardening:**
  - Di production, permintaan HTTP ditolak bila `APP_DEBUG=true`, `APP_KEY` kosong, `PAYMENT_GATEWAY=fake`, atau `APP_URL` bukan `https://`. Perintah artisan tidak diblokir, karena `composer install` (package:discover, sebelum `.env` ada), `key:generate`, dan `config:cache` justru dipakai untuk memperbaiki konfigurasi.
  - Header keamanan dipasang pada semua respons API; HSTS hanya di production lewat HTTPS.
  - `X-Request-Id` (dari proxy bila formatnya `[A-Za-z0-9._-]{8,64}`, selain itu UUID baru) dikembalikan di respons dan ikut di setiap baris log.
  - Kanal log `json` (`LOG_STACK=json`) untuk production.
- **Indeks baru:** `sales (status, completed_at)` untuk laporan per rentang.
- **`DemoSeeder`:**
  - membuat 12 produk berstok awal (satu menipis, satu habis), kasir `kasir.demo`, dan 10 anggota bersaldo awal;
  - semua lewat ledger, sehingga konsisten dengan buku mutasi;
  - password akun demo dari `DEMO_PASSWORD`;
  - ditolak di production dan dilewati bila data demo sudah ada;
  - belum membuat transaksi penjualan contoh.
- **Batas memori test** dinaikkan ke 512 MB di `phpunit.xml`, karena pembuatan OpenAPI (Scramble) di akhir suite melewati batas bawaan 128 MB.

## Kontrak frontend 0.9.0 (disetujui pemilik proyek, 2026-12-11)
- **Audit log hanya baca, khusus admin.** Membukanya tidak ikut dicatat. `user_agent` tidak ditampilkan.
- **Jenis objek audit** ditampilkan sebagai nama pendek:
  - Model di morph map tersimpan dengan aliasnya (mis. `sale`), model lain dengan nama kelas lengkap.
  - API menyeragamkan keduanya menjadi snake_case dari nama kelas (`member`, `wallet`, `user`); filter `auditable_type` mencocokkan kedua bentuk.
- **Filter `action` berawalan** hanya bila nilainya diakhiri titik (`wallet.`), agar `wallet` tidak ikut mencocokkan `wallet_x.*`.
- **Akun staf** terpisah dari akun anggota:
  - `/users` hanya untuk `admin` dan `kasir`; mengubah akun menjadi atau dari `anggota` tidak didukung.
  - Username tidak dapat diubah (menjadi jejak di audit dan struk), dan awalan `SPR-` dicadangkan untuk nomor anggota.
- **Minimal satu admin aktif.** Menonaktifkan atau menurunkan admin mengunci semua baris admin aktif (urut id) dalam transaksi, sehingga dua admin yang saling menonaktifkan bersamaan tetap menyisakan satu (diuji di `tests/Concurrency`).
- **Aksi terhadap akun sendiri** (nonaktifkan, ubah peran, reset password) ditolak 422. Ganti password sendiri lewat `/auth/change-password`.
- **Akun dengan shift terbuka tidak bisa dinonaktifkan**, karena kas shift itu harus ditutup dan dihitung oleh pemiliknya.
- **Filter penjualan per anggota** hanya mencakup penjualan yang tercatat atas nama anggota (bayar saldo atau pesanan online). Belanja tunai/QRIS di kasir tidak punya identitas anggota, karena kasir tidak menanyakan anggota.
- **Status top-up potong gaji** di saldo anggota:
  - Hanya bulan berjalan (WIB).
  - `credited` bila ada baris potong gaji yang sudah dikredit untuk periode itu; selain itu `pending`, termasuk bila anggota tidak ikut potong gaji (`expected_amount` 0).
  - Frontend menentukan teksnya.

## Kontrak frontend 0.10.0 (disetujui pemilik proyek, 2026-12-11)
- **Sumbernya pencocokan layar prototype dengan API.** Semua tambahan hanya data baca; tidak ada alur uang yang berubah.
- **`is_low_stock` di katalog** dihitung dari stok yang masih bisa dipesan (sudah dikurangi reservasi pesanan), bukan stok fisik, agar konsisten dengan `stock_available`. Produk tanpa stok minimum (0) tidak pernah ditandai menipis; produk habis ditandai lewat `in_stock`, bukan `is_low_stock`.
- **Filter `active` pada pesanan** memakai status efektif: `pending_payment` yang lewat batas dihitung selesai (`expired`) walau belum ditandai penjadwal, sama dengan filter `status`.
- **Daftar penjualan dan pesanan memuat barang** per baris. Paginasi tetap berlaku (maksimal 100 per halaman), sehingga beban kueri terbatas.

## Milestone 9a — simpanan dan pinjaman (disetujui pemilik proyek, 2026-12-11)
- **Sumbernya layar simpan pinjam di prototype frontend.** Aturan demo di `src/config.ts` frontend menjadi nilai bawaan `config('koperasi.savings_loan')`; semua angka dapat diubah lewat `.env` (lihat `.env.example`).
- **Persen disimpan dalam basis poin** (`100` = 1%), dan semua perhitungan memakai integer:
  - bunga flat per bulan = pokok × bunga, dibulatkan setengah ke atas ke rupiah;
  - biaya admin dihitung dengan cara yang sama dan dipotong saat pencairan (`net_disbursed`).
- **Pinjaman menyalin `interest_rate_bp` dan `admin_fee` saat diajukan.** Perubahan aturan tidak mengubah pengajuan atau pinjaman yang sudah ada.
- **Pokok per angsuran** dibulatkan ke atas ke `LOAN_PRINCIPAL_ROUNDING` (Rp 100); selisihnya masuk angsuran terakhir (sama dengan frontend). Kombinasi nominal–tenor yang membuat angsuran terakhir ≤ 0 ditolak.
- **Plafon** = min(`LOAN_PLAFON_MAX`, total simpanan × `LOAN_PLAFON_MULTIPLIER`), dibulatkan ke bawah ke `LOAN_PLAFON_ROUNDING`. *Diubah oleh AR-18 (kontrak 0.16.0): ditambah plafon dasar.*
- **Kelayakan mengajukan:**
  - anggota aktif;
  - tidak ada pengajuan yang menunggu maupun pinjaman berjalan (dijaga juga di database lewat kolom tersimpan `open_member_id` yang unik);
  - ~~plafon ≥ minimum pinjaman~~ (dihapus oleh AR-18).
- **Plafon diperiksa saat pengajuan, bukan saat persetujuan.** Admin yang memutuskan. Anggota yang sudah nonaktif ditolak saat pencairan (`MEMBER_INACTIVE`).
- **Status pinjaman** memakai bahasa Inggris seperti enum lain (`submitted`, `active`, `paid_off`, `rejected`). Frontend memetakan ke label `diajukan`/`aktif`/`lunas`/`ditolak`.
- **Nomor pinjaman** `PJM-YYMM-NNN` (bulan WIB, urutan bulanan). Pinjaman hasil migrasi bernomor `PJM-L<id impor>-<baris>`, dan nomor dari sistem lama disimpan di `legacy_number`.
- **Jadwal angsuran dimulai periode berjalan (WIB)**, seperti frontend.
  - Sejak M9b: periode pertama mulai bulan berjalan yang daftar potongannya belum dibuat (lihat M9b).
  - Tunggakan = angsuran belum dibayar yang periodenya sudah lewat; sejak M9b juga yang periodenya sudah diposting (gagal potong).
- **Ledger:**
  - Simpanan = jumlah `savings_transactions` per jenis; `savings_accounts.balance_*` hanya cache.
  - Pinjaman terbayar = jumlah `loan_payments`; `loans.principal_paid`/`interest_paid` dan `loan_installments.paid_at` hanya cache.
  - Kedua ledger tidak dapat diubah atau dihapus. `php artisan savings-loan:check` memeriksa kecocokannya.
- **Simpanan tidak dapat ditarik** (keputusan pemilik proyek). Tipe mutasi hanya `opening_balance`, `deposit`, dan `reversal`.
  - `reversal` membalik tepat satu setoran/saldo awal yang salah catat, sekali, dengan alasan dan audit. Ini bukan jalur penarikan.
  - Tombol "Tarik" di frontend harus dihapus.
- **Setoran manual hanya untuk simpanan sukarela** (tunai di kantor koperasi).
  - Simpanan pokok tercatat otomatis saat `POST /members`, dengan nominal `SAVINGS_PRINCIPAL_AMOUNT` (0 = tidak dicatat).
  - Impor anggota (M1) tidak mencatat simpanan pokok, karena anggota lama mendapat simpanannya lewat impor simpanan awal.
  - Simpanan wajib masuk lewat posting potong gaji (M9b).
- **Rute setoran bernama `/members/{member}/savings/sukarela`, bukan `.../deposits`.** Test penjaga saldo belanja melarang kata `deposit`/`top-up` di semua rute agar tidak ada jalur top-up saldo; penjaga itu tidak diubah.
- **Impor simpanan awal** (`opening_savings`):
  - satu baris per anggota (pokok, wajib, sukarela), nominal 0 dilewati;
  - tiap jenis hanya sekali mendapat saldo awal (unik di database);
  - simpanan pokok ditolak bila anggota sudah punya simpanan pokok;
  - commit wajib bersih dan cocok dengan total kontrol (total semua jenis), sama seperti impor saldo awal.
- **Impor pinjaman berjalan** (`opening_loans`):
  - Bunga dalam persen (`1`, `1,5`, `1.25%`) dikonversi ke basis poin.
  - Jadwal dibentuk ulang dengan rumus yang sama: pokok terbayar (nominal − sisa pokok) dibagi ke angsuran yang sudah dibayar, sisa pokok ke angsuran sisanya, bunga flat dari nominal. Dengan begitu sisa pokok selalu persis sama dengan berkas.
  - Angsuran terbayar dicatat sebagai satu pembayaran `migration`. Biaya admin dicatat 0, karena sudah dipotong di sistem lama.
  - Konsistensi yang diperiksa: angsuran terbayar < tenor; tanpa angsuran terbayar, sisa pokok harus sama dengan nominal (dan sebaliknya).
  - Total kontrol = total sisa pokok.
  - Anggota nonaktif tetap boleh punya pinjaman hasil migrasi.
- **Pelunasan dipercepat** = sisa pokok + bunga angsuran menunggak + bunga `LOAN_EARLY_PAYOFF_INTEREST_MONTHS` angsuran berikutnya (bawaan 1, yaitu bulan berjalan). Bunga sisanya tidak ditagih.
  - Rumus ini usulan; angka bulannya dapat diubah, dan rumusnya perlu dikonfirmasi pengurus.
  - Admin mengirim `amount` sesuai rincian; bila hitungan server sudah berubah, permintaan ditolak (`PAYMENT_TOTAL_MISMATCH`).
- **Angsuran tunai** selalu melunasi angsuran tertua yang belum dibayar, satu per permintaan, dengan `Idempotency-Key`. Pembayaran bersamaan dijaga dengan kunci baris pinjaman (diuji di `tests/Concurrency/LoanConcurrencyTest.php`).
- **Pengajuan bersamaan** dari anggota yang sama dijaga dengan kunci rekening simpanan dan indeks unik; hanya satu yang tercatat.
- **Hak akses.** Admin mengelola semuanya. Anggota hanya melihat simpanan dan pinjamannya sendiri dan mengajukan pinjaman. Kasir tidak punya akses. `GET /loan-rules` dan `GET /loan-simulation` terbuka untuk semua pengguna yang masuk.

## Milestone 9b — potong gaji simpan pinjam (disetujui pemilik proyek, 2026-12-12)
- **Alurnya mengikuti tab "Potong gaji" di prototype**: daftar potongan → unggah realisasi → rekonsiliasi → posting. Simpanan wajib dan angsuran tidak pernah menyentuh saldo belanja.
- **Daftar potongan disimpan sebagai snapshot** (`savings_loan_postings`, `_items`, `_installments`). Realisasi dicocokkan dengan daftar yang dikirim ke bagian keuangan, bukan dengan data terbaru.
  - Isinya: simpanan wajib (`SAVINGS_MANDATORY_MONTHLY`) untuk setiap anggota aktif, ditambah angsuran pinjaman berjalan berperiode itu yang belum dibayar.
  - **Anggota nonaktif yang masih punya pinjaman**: angsurannya masuk daftar, simpanan wajibnya tidak (keputusan default yang disetujui).
  - **Tunggakan bulan lalu tidak ikut dipotong**; tunggakan dibayar tunai (keputusan default yang disetujui).
  - Membuat ulang daftar membatalkan daftar lama yang belum diposting. Paling banyak satu daftar terbuka per periode (indeks unik `open_period`).
- **Posting berurutan** (keputusan default yang disetujui). Periode pertama = `SAVINGS_LOAN_POSTING_START`, atau bulan berjalan bila kosong. Sesudahnya selalu bulan setelah periode terakhir yang diposting. Periode yang bulannya belum tiba ditolak (`PERIOD_NOT_OPEN`).
- **Pinjaman yang dicairkan setelah daftar potongan dibuat** mulai diangsur bulan berikutnya, karena daftar sudah dikirim ke bagian keuangan. Bila daftar itu kemudian dibatalkan, jadwal pinjaman tidak berubah.
- **Realisasi**: kolom wajib `periode, no_anggota, terpotong`; `nama, total_potong, keterangan` opsional. Format periode sama dengan top-up (`2026-12`, `12/2026`, `12-2026`), dan nominal boleh ditulis `50.000`.
- **Rekonsiliasi per anggota** (aturan prototype; status dalam bahasa Inggris):
  - `full`/`partial`: nominal dialokasikan ke simpanan wajib dulu, lalu angsuran utuh satu per satu. Angsuran yang tidak tertutup gagal potong dengan keterangan dari keuangan, atau "Gaji tidak mencukupi untuk angsuran".
  - `failed`: terpotong 0. `missing`: tidak ada di berkas, dianggap tidak terpotong.
  - `mismatch`: terpotong < simpanan wajib atau > tagihan. Tidak ada yang dicatat, dan seluruh nominal menjadi dana belum teralokasi.
  - Baris berkas yang tidak cocok: `unknown_member`, `duplicate` (baris pertama yang dipakai), `period_mismatch`, `invalid_amount`. Nominalnya ikut dana belum teralokasi.
  - Angsuran yang sudah dibayar dengan cara lain sejak daftar dibuat dilewati (`skipped`); nominal untuk angsuran itu menjadi dana belum teralokasi.
  - Dana belum teralokasi tidak dicatat di mana pun; admin mengklarifikasinya ke keuangan lewat unduhan `follow-up.csv`.
- **Total kontrol** saat posting = total kolom `terpotong` di berkas, termasuk baris yang tidak cocok (keputusan default yang disetujui). Bila berbeda: `RECONCILIATION_MISMATCH`.
- **Posting** mencatat:
  - simpanan wajib sebagai `deposit` jenis `wajib`, merujuk ke posting;
  - satu `loan_payments` bertipe baru `payroll_deduction` per pinjaman;
  - alasan gagal potong di `loan_installments.deduction_failure`.
  
  Periode lalu terkunci (indeks unik `posted_period`). Posting yang sudah terjadi tidak dapat dibatalkan; koreksi simpanan lewat `reversal`, dan angsuran yang gagal potong dibayar tunai.
- **Posting memvalidasi ulang** di bawah kunci baris pinjaman dan jadwalnya. Bila ada angsuran yang sudah dibayar dengan cara lain sejak realisasi diunggah, posting ditolak `IMPORT_STALE` dan tidak ada yang dicatat; admin mengunggah ulang realisasi. Diuji di `tests/Concurrency/SavingsLoanPostingConcurrencyTest.php`.
- **Idempotensi posting** sama dengan top-up potong gaji: key dan total sama → posting yang sama (`Idempotent-Replayed: true`); key sama dengan total berbeda → `IDEMPOTENCY_KEY_REUSED`; key lain → `IMPORT_ALREADY_COMMITTED`.
- **Tunggakan** = angsuran belum dibayar yang periodenya < batas, dengan batas = bulan berjalan, atau bulan setelah periode terakhir yang diposting bila periode itu sudah mencapai bulan berjalan. Batas ini juga dipakai filter `overdue`, ringkasan, dan pelunasan dipercepat (bunga "angsuran berikutnya" dihitung mulai batas itu).
- **`down()` migrasi** tidak menghapus pembayaran `payroll_deduction` yang sudah tercatat; constraint tipe tetap mengizinkannya bila datanya ada.

## Kontrak 0.12.1 — perbaikan dokumen kontrak (disetujui pemilik proyek, 2026-12-12)
- **Hanya dokumen yang berubah.** Untuk AR-01/02/03 dari frontend, `openapi.json` dilengkapi lewat anotasi, tanpa mengubah JSON yang dikirim. Bentuk respons ditulis dengan `@var` pada kunci larik (resource, controller, `ReportService`). Respons ber-`Idempotency-Key` ditulis dengan atribut Scramble `#[Response]` untuk `201` dan `200`, karena status ditentukan saat berjalan.
- **Header idempotensi** dideklarasikan dengan atribut `App\Http\OpenApi\IdempotencyKeyHeader` dan `IdempotentReplayedHeader`. `OpenApiTest` gagal bila ada request ber-`RequiresIdempotencyKey` yang endpoint-nya tidak mencantumkan keduanya.
- **`X-Request-Id`** ditambahkan ke semua respons lewat document transformer di `AppServiceProvider`, sebagai `components.headers`.
- **Versi kontrak** ditulis tetap di `config/scramble.php` (bukan dari `.env`), dan `OpenApiTest` memastikan sama dengan entri teratas `docs/CHANGELOG-API.md`. Setiap rilis kontrak wajib memperbarui keduanya.
- **Penjaga skema:** `OpenApiTest` gagal bila ada respons sukses JSON bertipe `string`, larik tanpa tipe isi, objek tanpa properti, atau properti tanpa tipe. Pengecualian eksplisit hanya untuk daftar teks yang memang berisi teks (`errors`, `warnings`, `barcodes`).
- **Risiko:** anotasi `@var` tidak dicek terhadap nilai sebenarnya; bila bentuk respons berubah, anotasinya harus ikut diubah. Tipe yang ditulis sudah dicocokkan dengan cast model dan tipe request yang ada.

## Simpan pinjam masuk tahap 1 (permintaan klien, 2026-12-12)
- Simpan pinjam (M9a, M9b) berjalan di tahap 1 bersama unit toko. Tidak ada perubahan kode atau kontrak API; yang berubah ruang lingkup di `docs/spec.md`.
- Proses untuk pengurus dan admin, langkah go-live, dan keputusan yang perlu dikonfirmasi ada di `docs/SIMPAN-PINJAM.md`.
- Frontend menyambungkan layar simpan pinjam di milestone F9 (spec frontend diperbarui pada tanggal yang sama). Sampai F9 selesai, layar itu masih data demo.
- **PIN saat pengajuan pinjaman** (permintaan frontend AR-07): kontrak tidak memakai PIN. Bila pengurus menginginkannya, `POST /me/loans` ditambah field `pin` dengan aturan kunci yang sama seperti saldo; ini perubahan kontrak.

## Kontrak 0.13.0 — data tambahan untuk frontend (disetujui pemilik proyek, 2026-12-15)
- **Hasil QR tagihan** (`completed`) hanya dapat dilihat anggota yang menyetujuinya: QR yang sudah punya `member_id` menjawab 404 untuk anggota lain. Sisa saldo diambil dari mutasi `purchase` penjualan itu, sama seperti kode bayar.
- **Periode angsuran pertama** untuk pengajuan adalah perkiraan bila disetujui saat ini. Nilainya bisa bergeser bila daftar potongan bulan berjalan dibuat sebelum admin menyetujui. Nilai ini dihitung sekali per permintaan, bukan per pinjaman.
- **Nomor bukti setoran** hanya untuk setoran sukarela tunai di kantor, memakai `NumberSequence` harian (`SKR-YYYYMMDD-NNNN`, empat digit seperti nomor dokumen lain; prototype memakai tiga digit). Setoran sebelum versi ini, saldo awal impor, simpanan pokok, simpanan wajib, dan koreksi tidak bernomor. Baris ledger tidak pernah diubah untuk mengisi nomor.
- **Periode simpanan wajib** diambil dari posting potong gaji yang menjadi referensi mutasi, bukan kolom baru.
- **Urutan tunggakan** (`overdue_amount`) dihitung di database dengan batas tunggakan yang sama seperti filter `overdue`. Pinjaman tanpa tunggakan bernilai NULL dan berada di akhir pada urutan menurun.
- **AR-05 tidak dikerjakan di backend:** frontend memilih opsi (a) dan menghapus tombol CSV per kasir dan per metode bayar. Rinciannya tetap tampil di layar dari JSON laporan penjualan; CSV laporan penjualan hanya per hari.

## Kontrak 0.13.1 — perbaikan tipe di kontrak (disetujui pemilik proyek, 2026-12-15)
- **Hanya dokumen yang berubah** (AR-08, AR-10, AR-11, AR-12 dari frontend). JSON yang dikirim tidak berubah.
- **Periode top-up tidak lagi memakai `Rule::in`.** Aturan itu membuat Scramble menulis daftar bulan saat ekspor ke `openapi.json`. Karena CI membandingkan `openapi.json` hasil ekspor dengan berkas yang di-commit, CI akan gagal setiap kali bulan berganti (pertama kali 1 Januari 2027). Kini `period` divalidasi dengan pola `YYYY-MM`, lalu pilihan periode diperiksa di `after()`. Error tetap `VALIDATION_FAILED` di `period`.
- **`LoanSimulationResource`** menggantikan larik mentah di `GET /loan-simulation`, sesuai aturan satu API Resource per endpoint.
- **Test penjaga baru** `tests/Feature/OpenApiResponseTest.php`: memanggil endpoint simpan pinjam, simulasi, dan audit log dengan data uji, lalu mencocokkan setiap nilai respons dengan skema `openapi.json` (tipe, field wajib, field tidak terdokumentasi). Test lama hanya menangkap skema kosong. Tipe yang salah tulis seperti di AR-12 lolos dari test lama. Pemeriksa skemanya ditulis di test, tanpa dependensi baru.
  - Satu pengecualian: `meta.links[].page` dari paginator Laravel belum ada di skema paginasi Scramble (semua endpoint berpaginasi). Field ini tambahan, tidak dipakai frontend, dan belum didokumentasikan.
- **Peringatan Scramble** naik dari 3 ke 6. Dua peringatan "`@var` berlebihan" (`installment_numbers`, `audit-logs/actions`) keliru: tanpa `@var` tipenya kembali `mixed`, yaitu masalah AR-10/AR-12. Satu peringatan "model tidak diketahui" untuk `LoanSimulationResource`, sama seperti `OrderPreviewResource` yang membungkus larik.

## Kontrak 0.14.0 — profil anggota dan total bunga (disetujui pemilik proyek, 2026-12-16)
- **Nomor HP dan tanggal bergabung** ditampilkan ke anggota yang bersangkutan lewat `/me`. Anggota tidak dapat mengubahnya; perubahan tetap lewat admin.
- **Total bunga** dihitung dari jadwal angsuran bila sudah ada, karena jadwal adalah sumber tagihan (impor pinjaman lama juga membuat jadwal lengkap). Sebelum ada jadwal, dihitung dengan rumus bunga flat yang sama dengan simulasi dan pembuatan jadwal, memakai `interest_rate_bp` yang disalin saat pengajuan.

## Kontrak 0.15.0 — unduhan laporan Excel dan PDF (disetujui pemilik proyek, 2026-12-18)
- **Keputusan "ekspor hanya CSV" (Milestone 8) diganti.** Pemilik proyek meminta semua laporan dapat diunduh rapi tanpa perlu dirapikan lagi, dengan pilihan PDF dan Excel. CSV tetap ada.
- **Dependensi baru** (disetujui): `openspout/openspout` ^4.29 untuk Excel dan `dompdf/dompdf` ^3.1 untuk PDF.
  - Persetujuan menyebut `barryvdh/laravel-dompdf`. Yang dipakai langsung `dompdf/dompdf`, pustaka yang dibungkus paket itu, karena kita tidak memakai facade atau config publish-nya. Dependensinya lebih sedikit.
  - openspout 4.x dipilih karena 5.x mensyaratkan PHP 8.4, sedangkan proyek ini PHP ^8.3.
- **Satu definisi laporan untuk tiga format** (`App\Http\Support\Export\Report`). Setiap kolom punya judul CSV, judul tampilan, dan tipe: teks, kode, angka, rupiah, tanggal, tanggal-jam, periode, ya/tidak, atau persen.
- **CSV tidak berubah**: judul kolom snake_case, nilai mentah, nama berkas, dan batas baris sama seperti sebelumnya, agar pengolahan yang sudah ada tetap jalan. CSV hanya berisi tabel pertama laporan; untuk laporan penjualan itu rincian per hari.
- **Excel**:
  - Isi: kop koperasi (`STORE_*`), judul, periode, filter aktif, waktu cetak WIB dan nama pengunduh.
  - Ringkasan masuk sheet "Ringkasan". Laporan penjualan berisi sheet per hari, per metode bayar, dan per kasir.
  - Header berwarna dan dibekukan, filter kolom, format `Rp` dan tanggal sebagai angka/tanggal asli (bisa dihitung).
  - Baris TOTAL memakai `SUBTOTAL(9, …)`, sehingga total ikut menyesuaikan saat kolom difilter. Nilainya dihitung Excel saat berkas dibuka.
  - Pengaturan cetak: A4 lanskap (kartu stok dan mutasi: tegak), muat selebar halaman, header kolom diulang tiap halaman, dan nomor halaman.
  - Teks selalu ditulis sebagai sel teks, sehingga nilai berawalan `=` tidak pernah menjadi rumus.
- **PDF**:
  - Isi: kop, kotak ringkasan, tabel bernomor dengan header berulang, baris total, catatan, "Halaman x dari y", dan tanda tangan "Dibuat oleh" (nama pengunduh) serta "Mengetahui" (`EXPORT_SIGNER_TITLE`, `EXPORT_SIGNER_NAME`; nama kosong = garis titik-titik untuk ditandatangani).
  - Kota di atas tanggal tanda tangan: `EXPORT_CITY`.
  - Tabel dipecah per halaman, karena dompdf melambat tajam pada satu tabel panjang (3.000 baris: 140 detik dan 4,9 GB). Setelah dipecah, 1.000 baris ≈ 34 halaman, sekitar 5 detik, dan 250 MB.
  - Batas PDF `EXPORT_PDF_MAX_ROWS` (default 1.000 baris); di atas itu 422 dengan saran memakai Excel. Batas memori dinaikkan ke 512 MB selama render bila batas server lebih kecil.
- **Nilai enum** ditampilkan dengan nama Indonesia di Excel/PDF (mis. `completed` → "Selesai"); CSV tetap nilai mentah.
- **Ekspor baru simpan pinjam:** `format` di `GET /savings`, `GET /loans`, `GET /members/{member}/savings/transactions`, dan `GET /savings-loans/summary`. Ini memperluas keputusan AR-05: unduhan per kasir dan per metode bayar kini ada di Excel/PDF laporan penjualan.
- **Daftar potongan dan realisasi tindak lanjut** punya rute baru tanpa `.csv` (`/deduction-list`, `/follow-up`) dengan `format` wajib `csv|xlsx|pdf`. Rute `.csv` lama tetap. Berkas baris bermasalah impor dan potong gaji tetap hanya CSV, karena dipakai untuk diperbaiki lalu diunggah ulang.
- **`/me/orders`** tetap menerima `format` di kontrak, karena memakai request yang sama dengan `/orders`, tetapi endpoint anggota tidak mengunduh berkas. Ini sama seperti sebelumnya untuk CSV.

## Kontrak 0.16.0 — pinjaman tanpa syarat simpanan, AR-18 (keputusan pengurus 2026-12-21, rencana disetujui pemilik proyek)
- **Simpanan bukan lagi syarat mengajukan.** Semua anggota aktif boleh mengajukan, termasuk yang simpanannya Rp 0. Pengurus menilai kelayakan saat meninjau. `LoanService::eligibility()` tidak lagi menolak karena simpanan; syarat lain tetap (anggota aktif, satu pinjaman per anggota, nominal minimum, tenor tersedia, nominal dapat dibagi ke tenor).
- **Batas nominal: plafon dasar (opsi B dari tiga usulan).** Plafon = min(`LOAN_PLAFON_MAX`, max(`LOAN_PLAFON_BASE`, total simpanan × `LOAN_PLAFON_MULTIPLIER` dibulatkan ke bawah ke `LOAN_PLAFON_ROUNDING`)).
  - Dipilih karena mencakup opsi A (isi `LOAN_PLAFON_BASE` = `LOAN_PLAFON_MAX`) lewat konfigurasi saja, simpanan besar tetap menaikkan plafon, dan arti field `plafon` tetap "batas nominal anggota ini".
  - Opsi C (tanpa plafon per anggota) tidak dipilih: hasilnya sama dengan A, dan `plafon` kehilangan arti per anggota.
- **Nilai bawaan `LOAN_PLAFON_BASE` = Rp 500.000**, sama dengan pinjaman minimum. Ini pilihan paling hati-hati; pengurus menaikkannya lewat `.env` sesuai kebijakan.
- **Plafon dasar di bawah pinjaman minimum dianggap sama dengan minimum**, agar setiap anggota aktif selalu dapat mengajukan setidaknya nominal minimum. `GET /loan-rules` mengirim nilai setelah penyesuaian ini.
- **Plafon dasar tidak dibulatkan** ke `LOAN_PLAFON_ROUNDING`; nilainya dipakai apa adanya dari konfigurasi.
- **Satu rumus untuk semua tempat** (`LoanCalculator::plafon()`): batas nominal pengajuan, `SavingsAccountResource.plafon`, dan kolom plafon di ekspor `GET /savings`. Catatan di ekspor menuliskan rumus dengan angka aturan saat laporan dibuat.

## E1 — gaya laporan PUSKOPAD (rencana disetujui pemilik proyek, 2026-12-21)
Rencana: `docs/RENCANA-PUSKOPAD.md` bagian A.3. Menggantikan rincian tampilan Excel/PDF di kontrak 0.15.0; isi, kolom, batas baris, dan CSV tidak berubah.
- **Gaya PUSKOPAD menjadi gaya semua ekspor Excel dan PDF**, bukan varian tersendiri. Acuan: `docs/referensi/format-laporan-toko-puskopad.md`.
- **PDF:**
  - Kop: logo di kiri (bila ada), nama koperasi tebal dan "alamat | Telp. … | Email: …" di tengah, garis hitam di bawahnya. Warna hijau/emas dihapus.
  - Judul HURUF BESAR rata tengah. Baris info: periode dan filter di kiri; "Tanggal Cetak" dan "Dicetak oleh" di kanan.
  - Ringkasan berupa tabel kecil "label | nilai" (dua pasang per baris).
  - Tabel bergaris hitam, kepala kolom #f0f0f0 tebal, tanpa zebra. Baris total berlabel "TOTAL KESELURUHAN".
  - Tanda tangan di kanan: "Malang, dd Bulan yyyy" / jabatan / ruang / nama tebal bergaris bawah, atau "( ...... )" bila nama kosong. Blok "Dibuat oleh" dihapus; nama pengunduh pindah ke baris info.
  - Huruf tetap **DejaVu Sans** (keputusan 4): Helvetica/Arial bawaan dompdf tidak dapat menulis karakter di luar Latin-1 di data anggota atau produk.
  - Ukuran potongan tabel per halaman disesuaikan dengan baris yang lebih tinggi (garis hitam, 8 pt): 38 baris tegak, 24 baris lanskap. Diuji dengan 1.000 baris: tidak ada halaman yang terpotong. Kolom No dilebarkan agar nomor 4 digit tidak terbungkus.
- **Excel:**
  - Setiap sheet: baris 1–3 digabung selebar tabel (nama koperasi, judul huruf besar, "Periode … | filter … | Tanggal Unduh … oleh …"), lalu tabel, lalu tanda tangan di kolom kanan.
  - **Sheet "Ringkasan" dihapus.** Ringkasan dan catatan pindah ke sheet pertama: ringkasan di atas tabel, catatan di bawahnya. Laporan berisi beberapa tabel (penjualan) tetap satu sheet per tabel; kop dan tanda tangan ada di setiap sheet, karena setiap sheet dicetak sendiri.
  - **Kolom No ditambahkan** di depan tabel, sama dengan PDF dan PUSKOPAD. CSV tidak berubah.
  - Header dibekukan dan filter kolom **dipertahankan** (keputusan 1), walau PUSKOPAD tidak memakainya, karena tidak terlihat saat dicetak.
  - Tanpa logo: openspout 4.33 tidak dapat menyisipkan gambar, dan Excel PUSKOPAD juga berisi teks saja.
  - Label info memakai "Tanggal Unduh" (keputusan 5); PDF memakai "Tanggal Cetak".
- **Penanda tangan (keputusan 3):** laporan toko (stok, penjualan, produk terlaris, transaksi, shift, pesanan, kartu stok) ditandatangani `EXPORT_SIGNER_TITLE` (bawaan "Kalak Toko") dan `EXPORT_SIGNER_NAME`. Laporan lain (simpanan, pinjaman, ringkasan simpan pinjam, daftar potongan, realisasi, potong gaji saldo, saldo anggota, mutasi saldo, mutasi simpanan, log audit) ditandatangani `EXPORT_APPROVER_TITLE` (bawaan "Pengurus Koperasi") dengan nama "( ...... )".
  - `Report::approver()` menambah blok "Mengetahui, Pengurus Koperasi ( ...... )" di kiri. Belum dipasang di laporan mana pun; dipakai laporan E2 yang memerlukannya.
- **Logo (keputusan 2):** berkas resmi belum diterima. `EXPORT_LOGO_PATH` menunjuk berkas PNG/JPEG di `storage/app` (folder itu tidak masuk git). Berkas tidak ada atau bukan gambar = kop tanpa logo, bukan error. Logo dikirim ke dompdf sebagai data URI.
- **Identitas PRIMKOP** (nama, alamat, telepon, email, kota) diisi di `.env.example`. Bawaan di `config/koperasi.php` tetap netral agar fixture test stabil. `EXPORT_SIGNER_TITLE` bawaan berubah dari "Ketua Koperasi" ke "Kalak Toko".
- **Orientasi:** Laporan Stok kini A4 tegak seperti "Daftar Persediaan" PUSKOPAD. Laporan Transaksi Penjualan tetap lanskap karena masih 15 kolom; kolomnya disamakan di E2.
## E2 — laporan toko format PUSKOPAD (rencana disetujui pemilik proyek, 2026-12-21)
Rencana: `docs/RENCANA-PUSKOPAD.md` bagian A.4. Kolom Excel/PDF setiap laporan mengikuti `docs/referensi/format-laporan-toko-puskopad.md` kolom demi kolom. Kontrak 0.17.0.
- **Keputusan 4, cara bayar → kolom PUSKOPAD:**
  - tunai → Tunai;
  - QRIS → Transfer;
  - saldo anggota → kolom tambahan **"Saldo"** di antara Kupon dan Transfer;
  - Kredit dan Kupon selalu 0 sampai fitur kredit belanja dan kupon dibuat.

  Saldo tidak dimasukkan ke Kupon karena kupon akan menjadi fitur terpisah. Berlaku di Rekap Belanja Anggota dan Rekap Bulanan.
- **Keputusan 5, Jasa = HPJ − HPP:**
  - HPJ = total item setelah diskon (Σ `sale_items.total`; diskon transaksi sudah dialokasikan ke item);
  - HPP = harga beli snapshot × qty.

  Angkanya sama dengan "laba kotor" laporan penjualan. Label "Jasa" hanya dipakai di laporan E2. Perlu dikonfirmasi bahwa PUSKOPAD juga menghitung dari harga setelah diskon.
- **NRP/NIP sebelum U1** berisi nomor anggota (`SPR-…`); Pangkat "–". Sejak U1 (0.18.0) diisi NRP dan pangkat; lihat bagian U1.
- **Snapshot HPP/HPJ opname:** `stocktake_items.unit_cost` dan `unit_price` diisi dari produk saat hitungan disimpan, sama seperti stok sistem. Baris opname sebelum migrasi diisi harga produk saat migrasi dijalankan, jadi nilai selisih opname lama memakai harga saat itu.
- **Pembelian:**
  - jenis selalu "Primer" (Toko Sekunder belum ada);
  - metode bayar dan jatuh tempo belum dicatat, jadi ditulis "–";
  - Nilai Jual (HPJ) memakai harga jual produk **saat laporan dibuat**, karena pembelian tidak menyimpan harga jual;
  - unduhan tanpa `status` hanya memuat faktur aktif; JSON tetap semua status.
- **Lembar kerja opname** adalah endpoint baru `GET /stocktakes/{id}/worksheet` berisi semua produk aktif, bukan ekspor `/stocktakes/{id}/items`, karena lembar kerja dicetak sebelum menghitung.
  - Mutasi dihitung dari awal bulan opname dibuat (WIB) sampai saat cetak.
  - Bln Lalu = Σ mutasi sebelum awal bulan.
  - Belanja = pembelian − pembatalan pembelian.
  - Jual = penjualan − void/retur.
  - Sisa = stok sistem saat cetak.
  - Penyesuaian, opname, dan stok awal tidak punya kolom sendiri; catatan kaki menjelaskan selisihnya.
- **Riwayat stok opname** ada di `GET /reports/stocktakes`, satu baris per barang dari opname yang sudah dikonfirmasi, karena `GET /stocktakes` berisi satu baris per opname. Tanda tangan: "Petugas" di kanan, "Mengetahui / Menyetujui, Kalak Toko / Pengurus Koperasi" di kiri.
- **Tanda tangan per laporan:**

  | Laporan | Kanan | Kiri |
  |---|---|---|
  | Persediaan, Barang Terjual, Riwayat Belanja | Kalak Toko | — |
  | Riwayat Transaksi | Petugas/Kasir | Mengetahui, Pengurus Koperasi |
  | Rekap Belanja Anggota, Rekap Bulanan | Kalak Toko | Mengetahui, Pengurus Koperasi |
  | Lembar Kerja Opname | Penanda tangan: Penanggung Jawab Toko (nama dari `EXPORT_SIGNER_NAME`) | Petugas (tanpa "Mengetahui") |
- **Orientasi:**
  - tegak: Persediaan, Lembar Kerja Opname, Barang Terjual, Riwayat Transaksi (kini 7 kolom), Rekap Bulanan;
  - lanskap: Riwayat Belanja, Riwayat Opname, Rekap Belanja Anggota.
- **Rekap Bulanan:** kolom Jumlah/Nilai memuat rupiah dan qty sekaligus, jadi ditulis sebagai angka "1.000.000" tanpa "Rp"; satuannya ada di Keterangan. Pembelian/Kulakan = faktur aktif dengan tanggal pembelian di bulan itu, satu baris karena metode bayar pembelian belum dicatat.
- **Rekap Belanja Anggota:** hanya transaksi selesai milik anggota (kasir dan online). Jumlah dan nilai transaksi tanpa anggota disebut di catatan kaki.
- **CSV:** kolom lama tetap ada dengan nama dan urutan yang sama. Kolom baru ditambahkan di akhir:
  - stok: `barcode`, `harga_jual`;
  - produk: `barcode`, `kategori`, `satuan`;
  - transaksi: `pelanggan`, `pembayaran`.
- **Lapisan ekspor:**
  - `Column::group()` untuk kepala tabel dua baris;
  - `Column::excelOnly()` untuk kolom yang hanya ada di Excel (Jatuh Tempo);
  - `Report::approver($title, $lead)` untuk mengganti teks "Mengetahui,";
  - `Report::csvOrder()` untuk mengunci urutan CSV.
- **Belum dikerjakan:** format tutup shift A4 PUSKOPAD belum pernah terlihat, jadi Laporan Shift Kasir tetap memakai gaya E1 tanpa perubahan kolom.

## U1 — data anggota USIPA (rencana dan jawaban disetujui pemilik proyek, 2026-12-21)

Prasyarat E3 dan bridging (RENCANA-PUSKOPAD §2). Kontrak 0.18.0.

**NRP sebagai nomor anggota**
- NRP/NIP/No Anggota USIPA disimpan di `members.member_number`. Pemilik proyek memilih "NRP sebagai primary key" dalam bentuk ini: NRP wajib, unik, menjadi username login, dan menjadi kunci pencocokan di semua impor CSV (`no_anggota`) dan laporan.
- `members.id` tetap menjadi kunci relasi database. Alasannya: koreksi NRP yang salah ketik tidak menyentuh tabel dompet, simpanan, pinjaman, dan penjualan. Mengganti primary key seluruh relasi ditawarkan dan tidak dipilih.
- Format NRP: 1–18 angka. USIPA memakai NRP 18 digit maupun nomor pendek 1–3 digit. Disimpan sebagai teks, sehingga nol di depan tetap ada. Spasi di berkas impor dibuang.
- Nomor `SPR-xxxx` otomatis dihapus, bersama sequence `member_number` dan test konkurensinya. Anggota lama di database pengembangan masih bernomor `SPR-…` sampai diubah lewat `PATCH /members/{id}`. Produksi belum berjalan, jadi tidak ada migrasi data.
- NRP boleh dikoreksi admin. Username ikut berubah dan perubahannya dicatat di audit `member.number_changed`.
- Username staf yang seluruhnya angka ditolak supaya tidak bertabrakan dengan NRP.

**Pangkat dan satker**
- Tabel master `ranks` (`name`, `sort_order`, `deduction_amount`, `is_active`) dan `satkers` (`name`, `is_active`), dengan pola sama seperti unit kerja: tidak ada hapus, nonaktifkan saja.
- Daftar pangkat (27) dan satker (1: RS Tk.II dr. Soepraoen) disalin dari Master Data USIPA pada 2026-12-22 ke `UsipaReferenceSeeder`, yang dipanggil oleh `DatabaseSeeder` dan `DemoSeeder`. `sort_order` mengikuti urutan dropdown USIPA (kelipatan 10 agar mudah disisipi). Seeder idempoten: baris yang sudah ada tidak diubah.
- USIPA tidak punya potongan per pangkat: master pangkatnya hanya berisi nama, dan potongan pinjamannya berupa persentase dari plafon. Karena itu `deduction_amount` hasil seeder kosong (null). Kolom ini tetap ada agar admin bisa mengisinya bila koperasi menetapkan potongan per pangkat.
- Satker dibiarkan kosong; admin mengisinya sendiri (keputusan pemilik proyek).
- `rank_id` dan `satker_id` anggota boleh kosong, karena data anggota lama baru masuk lewat impor. Pangkat dan satker yang dipilih harus aktif.
- Impor anggota mencocokkan nama pangkat/satker ke master tanpa membedakan huruf besar/kecil. Nama yang tidak ada di master membuat baris bermasalah; master tidak dibuat otomatis.

**Status keanggotaan**
- `membership_status`: `active`/`mutation`/`retired`/`deceased` (Aktif/Mutasi/Pensiun/Meninggal Dunia), terpisah dari `status` akun (aktif/nonaktif).
- Meninggal Dunia sekaligus menonaktifkan akun dan mengakhiri sesi. Mutasi dan Pensiun tidak mengubah akun (keputusan pemilik proyek).
- Akun anggota Meninggal Dunia tidak bisa diaktifkan (`MEMBER_DECEASED`). Bila status salah input, kembalikan dulu status keanggotaannya, lalu aktifkan akun secara terpisah.
- Setiap perubahan dicatat di audit `member.membership_status_changed` beserta alasan. Tanggal perubahan = waktu audit; belum ada kolom tanggal efektif (TMT).
- Tindakan simpanan USIPA (mutasi/pensiun/meninggal/ambil simpanan) **tidak** dikerjakan di U1 (RENCANA-PUSKOPAD §6).

**Lain-lain**
- `usipa_customer_id` (ID Pelanggan USIPA) boleh kosong dan unik bila diisi.
- Rekap Belanja Anggota (E2): NRP/NIP = `member_number` dan Pangkat dari master. Ditambah filter `rank_id`/`satker_id`.
- Data demo: NRP 21010001–21010010.

## E3 — berkas format USIPA (rencana dan jawaban disetujui pemilik proyek, 2026-12-22)

Kontrak 0.19.0. Admin mengunduh berkas dari aplikasi, lalu mengunggahnya lewat fitur Import USIPA.

**Template**
- Susunan dan teks judul kolom disalin persis dari tiga template resmi USIPA, yang diunduh dari menu Import USIPA pada 2026-12-22: `Template_Import_Anggota.xls`, `Template_Import_Simpanan.xlsx`, dan `Template_Import_Pinjaman_dan_Angsuran_*.xlsx`. Hanya judul kolom dan susunan yang diambil; data anggota di template tidak disimpan. Teksnya ada di konstanta `UsipaExportService`. Bila USIPA mengubah template, konstanta itu harus diperbarui.
- Format berkas mengikuti apa yang diterima form Import USIPA (keputusan terbuka #6):
  - **Anggota:** USIPA menerima `.xls`/`.csv` saja. openspout tidak dapat menulis `.xls`, jadi berkasnya **CSV** (UTF-8 dengan BOM, koma, judul kolom di baris 1).
  - **Simpanan:** `.xlsx` (bawaan) atau CSV. Judul kolom di baris 1.
  - **Pinjaman:** `.xlsx` saja, karena template pinjaman memakai dua sheet. Sheet "Input Pinjaman & Angsuran" berisi judul dan petunjuk di baris 1–3, judul kolom di baris 4, dan data mulai baris 5. Sheet "Data Anggota" berisi daftar pilihan anggota.
- Berkas Excel ditulis polos (`ImportFileWriter`), tanpa kop, tanda tangan, atau kolom No dari gaya E1, agar judul kolom berada di baris yang dibaca pengimpor. Teks selalu ditulis sebagai sel teks: NRP 18 digit tidak berubah menjadi angka, dan teks berawalan `=` tidak menjadi rumus.

**Isi**
- **Anggota baru:** anggota yang dibuat sejak unduhan berkas anggota terakhir (dicari dari audit log `usipa_export.members`, sehingga tidak perlu tabel baru). Bila belum pernah diunduh, semua anggota. Admin dapat menimpa batas ini dengan `since` (tanggal WIB). Anggota yang dibuat di detik yang sama dengan unduhan terakhir ikut lagi: lebih baik muncul dua kali daripada terlewat.
- **Limit USIPA** (wajib dan tidak boleh nol di USIPA) = plafon pinjaman aplikasi menurut aturan saat berkas dibuat, paling sedikit `plafon_base`.
- Email, tempat/tanggal lahir, alamat, jenis kelamin, dan agama tidak disimpan aplikasi (keputusan terbuka #8), jadi kolomnya kosong.
- **Simpanan berisi setoran periode, bukan saldo** (keputusan terbuka #7). Form Import Simpanan USIPA meminta metode pembayaran Kas/Bank, dan templatenya terisi 0 serta tanggal hari ini untuk setiap anggota. Artinya USIPA mencatat isi berkas sebagai setoran. Mengisi saldo akan menggandakan simpanan di USIPA.
  - Simpanan wajib potong gaji masuk ke periode daftar potongannya, walaupun diposting di bulan berikutnya. Setoran lain dan koreksi (baris pembalik) masuk ke bulan pencatatannya (WIB).
  - Saldo awal (`opening_balance`) tidak ikut, karena sudah ada di USIPA.
  - Anggota tanpa setoran pada periode itu tidak ditulis. Koreksi bisa membuat nilai negatif; nilai itu tetap ditulis apa adanya.
  - Tanggal = akhir periode, paling lambat hari ini.
- **Pinjaman** = pinjaman yang dicairkan pada periode itu (WIB), beserta posisi angsurannya saat berkas dibuat: tenor sudah dibayar, sisa pokok, dan sisa bunga.
  - Bunga (%) = `interest_rate_bp / 100` per bulan (flat, sama dengan USIPA).
  - Biaya administrasi = biaya admin pinjaman. Asuransi 0 dengan metode "Potong Pencairan", karena aplikasi tidak memungut asuransi. Pencairan bersih = jumlah pinjaman − biaya admin.
  - Jenis Bayar selalu "Potong Gaji (PG)" (keputusan pemilik proyek).
  - Kolom A memakai teks pilihan USIPA "NRP - Nama (Pangkat) [ID: id pelanggan]". Anggota tanpa ID Pelanggan USIPA ditulis tanpa bagian "[ID: …]"; USIPA kemungkinan menolaknya sampai anggota itu terdaftar dan ID-nya diisi.
- Sheet "Data Anggota" berisi semua anggota, urut nama. Status ditulis dengan teks USIPA: `aktif`, `mutasi`, `pensiun`, `meninggal_dunia`.

**Akses**
- Hanya admin (gate `viewReports`), dengan throttle `documents`. Setiap unduhan dicatat di audit log (`usipa_export.members`/`savings`/`loans`) beserta parameter dan jumlah baris.

**Belum terbukti**
- Milestone ini baru dianggap selesai setelah ketiga berkas berhasil diimpor ke USIPA dalam uji bersama pemilik proyek (RENCANA-PUSKOPAD A.2). Yang belum pasti: apakah pengimpor USIPA menerima CSV ber-BOM, dan apakah kolom A pinjaman boleh berisi teks pilihan yang tidak ada di sheet "Data Anggota" USIPA.
## B0 — lingkungan dev dan prod (rencana bridging disetujui pemilik proyek, 2026-12-22)

Rencana lengkap: `docs/RENCANA-BRIDGING.md`, disetujui dengan usulan bawaan K3–K8. K1 (data yang dipakai PUSKOPAD, kontak teknis) belum terjawab, sehingga B2–B4 ditahan sampai ada jawaban.

- Dua instans di satu VPS (dev `dev.koperasi.example`, prod `koperasi.example`; domain contoh sampai ditentukan). Direktori, database, user DB, pool PHP-FPM, cron, dan queue terpisah. Dev hanya berisi data sintetis.
- `BRIDGING_ENVIRONMENT` (`sandbox`/`production`) menandai instans. Bawaannya `sandbox`, sehingga prod **wajib** menyatakan `production` secara eksplisit. Instans prod yang sudah berjalan sebelum B0 harus menambahkan variabel ini sebelum deploy versi ini; tanpa itu API menolak melayani (error 500).
- Penjaga production menolak tiga hal di APP_ENV=production: `BRIDGING_ENVIRONMENT≠production`, `SANCTUM_TOKEN_PREFIX` berawalan `rstdev_`, dan `SCRAMBLE_DOCS_ENABLED=true`. Tujuannya agar `.env` dev yang tersalin ke prod langsung gagal, bukan diam-diam melayani.
- `SANCTUM_TOKEN_PREFIX` dipakai Sanctum saat membuat token. Token baru ada di B1; prefix sudah dikonfigurasi sekarang agar setiap token yang pernah terbit sudah berprefix lingkungan.
- Dokumentasi API interaktif: Scramble membuka `/docs/api` hanya di APP_ENV=local. Di instans dev (APP_ENV=staging) `SCRAMBLE_DOCS_ENABLED=true` hanya membuka `/docs/bridging`, lewat gate `viewApiDocs`; lihat "Sandbox siap diakses PUSKOPAD".
- `scripts/deploy.sh dev [cabang]` / `prod vX.Y.Z`:
  - Prod hanya dari tag rilis.
  - Skrip menolak berjalan bila `BRIDGING_ENVIRONMENT` di `.env` direktori itu tidak cocok dengan target.
  - Bila satu langkah gagal setelah `down`, instans dibiarkan dalam mode pemeliharaan.
  - Rollback = deploy tag sebelumnya, dengan aturan migrasi aditif.
  - Skrip hanya diperiksa sintaks dan validasi argumennya di lokal; belum dijalankan di server sungguhan.
- Deploy otomatis dari GitHub Actions belum dipakai (K7).
## B5 — paket sandbox PUSKOPAD (rencana disetujui pemilik proyek, 2026-12-22)

Kontrak bridging 0.2.0. Kontrak API utama tidak berubah. B5 dikerjakan sebelum B2–B4 karena K1 belum terjawab (RENCANA-BRIDGING §8).

**Endpoint anggota**
- `GET /members`, `GET /members/{member_number}`, `GET /master/ranks`, dan `GET /master/satkers`, semuanya dengan cakupan `members`.
- `phone` ikut dikirim karena tercantum di §5 yang sudah disetujui. K4 hanya menyangkut data pribadi yang belum disimpan RST.
- Anggota dicari menurut NRP di controller, bukan lewat route model binding. Akibatnya token tanpa cakupan selalu mendapat 403, termasuk untuk NRP yang tidak ada, sehingga keberadaan NRP tidak bisa ditebak. Dengan binding, `SubstituteBindings` di grup berjalan sebelum `bridging.scope` dan menjawab 404 lebih dulu.
- Validasi parameter memakai `$request->validate()`, bukan FormRequest, karena jumlah baris untuk log akses disimpan di atribut request asli. Salinan atribut milik FormRequest tidak terbaca middleware log, dan Laravel tidak menyuntikkan FormRequest dan `Request` sekaligus.
- Respons 404 untuk endpoint berparameter path ditambahkan ke OpenAPI lewat transformer, karena Scramble tidak mendeteksi `firstOrFail()` pada query builder.

**Sinkron bertahap** (`App\Support\SyncCursor`, dipakai ulang di B2–B4)
- Urutan `(updated_at, id)` dengan indeks baru `members(updated_at, id)`. `updated_since` bersifat inklusif (`>=`), sehingga baris di detik yang sama dengan `server_time` tidak terlewat. Duplikat ditangani upsert per `id` di sisi PUSKOPAD.
- PUSKOPAD menyimpan `server_time` dari **halaman pertama**, bukan halaman terakhir. Perubahan yang terjadi selama sinkron pasti punya `updated_at` sesudah waktu itu, sehingga sinkron berikutnya tetap mengambilnya walau transaksinya baru commit setelah halaman terakhir diambil.
- Kursor berisi `[updated_at UTC, id]` dalam base64url. Kursor tidak terikat filter, jadi pemanggil wajib mengirim ulang filter yang sama. Isi kursor divalidasi ketat (format waktu, id positif); kursor yang tidak valid menghasilkan 422 pada field `cursor`.

**Sandbox**
- `BridgingSandboxSeeder` menjalankan `DemoSeeder` (10 anggota), lalu menambah 40 anggota sintetis dan satker "Satker Uji Sandbox". Data dibuat deterministik tanpa Faker, karena di server dev composer dipasang `--no-dev`.
- Distribusi: 38 aktif, dan masing-masing 4 mutasi, pensiun, serta meninggal. Anggota tidak aktif mendapat status akun `inactive`. Separuh NRP 18 digit. Sebagian tanpa ID Pelanggan USIPA, pangkat, satker, atau telepon.
- Seeder ditolak bila `APP_ENV=production` atau `BRIDGING_ENVIRONMENT=production`, dan dilewati bila sudah pernah dijalankan.
- `bridging:sandbox-reset` hanya berjalan bila APP_ENV bukan production **dan** `BRIDGING_ENVIRONMENT=sandbox`, serta meminta konfirmasi (kecuali `--force`). Urutannya: `migrate:fresh`, `DatabaseSeeder`, `BridgingSandboxSeeder`, lalu membuat klien "PUSKOPAD Sandbox" (semua IPv4/IPv6) dengan token berisi semua cakupan. Test hanya mencakup penjaga dan konfirmasi, karena `migrate:fresh` tidak bisa dijalankan di dalam transaksi test. Alur penuh diuji manual di database lokal terpisah, lalu `scripts/bridging-smoke.sh` dijalankan ke server lokal dan lolos.
- Data simpanan, pinjaman, potongan, dan toko untuk sandbox ditambahkan di B2–B4 bersama endpointnya.

**Belum bisa dicentang dari sisi kode:** "PUSKOPAD berhasil memanggil semua endpoint di dev" dan "checklist go-live disetujui pengurus". Keduanya menunggu instans dev terpasang dan konfirmasi dari pihak luar.
## Deployment di server RS (keputusan pemilik proyek, 2026-12-23)

Menggantikan target VPS dan Nginx di `docs/spec.md` dan `docs/RENCANA-BRIDGING.md` §6.

- Server Ubuntu dengan Apache milik RS, dipakai bersama aplikasi lain. Folder: `koperasi` (frontend), `koperasi-api` (prod), `koperasi-api-dev` (sandbox). Dev tanpa frontend.
- Prod dan dev adalah clone terpisah dengan `.env`, database, dan user database sendiri.
- Folder API ditutup di tingkat server Apache; hanya `public/` yang dibuka di virtual host masing-masing, karena situs lain di server bisa membuka `/var/www`.
- Prod memakai pool PHP-FPM sendiri, bukan `www`, agar `.env` tidak terbaca aplikasi lain. Perintah memakai `php8.3` karena `php` di server bisa versi lain.
- Belum diketahui: domain, versi Ubuntu dan MySQL, dan apakah ada proxy di depan Apache. `trustProxies` belum diatur sampai alamat proxy diketahui.

## B6 — bridging siap dipakai PUSKOPAD (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.8.0. API utama tidak berubah.

- Angsuran semua pinjaman dan kredit dikirim lewat `/loan-installments` dan `/store/credit-installments`. Ini mengoreksi B4b, yang menganggap jadwal per nomor cukup untuk melihat tunggakan: satu permintaan per pinjaman terlalu banyak untuk batas 60 per menit, dan gagal potong tidak mengubah `updated_at`.
- Keduanya posisi saat ini (kursor per `id`), bukan sinkron bertahap, karena status menunggak juga berubah hanya karena bulan berganti.
- Contoh klien ditulis untuk PHP 7.4 ke atas karena versi di PUSKOPAD belum diketahui, dan menyimpan ke berkas JSON sebagai pengganti database. Sudah dijalankan ke sandbox lokal dengan PHP 7.4, termasuk kasus 429, 503, token salah, dan salah lingkungan.

## B4b — kredit belanja di API bridging (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.7.0, kontrak API 0.25.0. Dikerjakan sebelum K1 terjawab.

- Kredit yang dibatalkan tetap dikirim dengan status `cancelled` dan sisa 0, karena PUSKOPAD mungkin sudah menyimpannya sebagai berjalan.
- Laporan Angsuran Macet dan Pelanggan Kredit tidak punya endpoint sendiri: sisa hutang dihitung dari `/store/credits`, dan tunggakan terlihat di jadwal angsuran per kredit.
- `/store/credit-limits` dikirim utuh, karena limit bisa berubah lewat pangkat atau aturan bawaan tanpa mengubah data anggota. Hanya anggota berakun aktif, sama dengan Laporan Master Limit Kredit.
- `created_at` kredit hasil impor adalah tanggal kredit di sistem lama; pembayaran `migration` bertanggal saat impor. Sinkron `/store/credits` memakai `updated_at`, jadi kredit impor tidak terlewat.
- `by_payment_method` di `GET /reports/sales` kini memuat kredit belanja, yang terlewat sejak KB1.
- Seeder sandbox memberi anggota demo 21010001 batas kredit khusus Rp 1.000.000, karena batas bawaan 0.

## B4a — toko di API bridging (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.6.0, kontrak API 0.24.0. Dikerjakan sebelum K1 terjawab. Kredit belanja menyusul di B4b.

- Laporan per bulan memakai query `ReportService` yang sama dengan API utama; query riwayat pembelian dan opname dipindah ke sana. Respons utuh tanpa halaman, karena satu bulan dibatasi jumlah anggota, barang, atau faktur.
- `closed` = bulan sudah lewat (WIB), bukan terkunci: retur, pembatalan faktur, dan faktur mundur masih mengubah angkanya.
- Rincian barang per transaksi tidak dikirim, karena menunjukkan isi belanja tiap anggota. Ditambahkan hanya bila PUSKOPAD membutuhkannya.
- Persediaan hanya posisi saat ini, karena harga beli lama tidak tersimpan. Hanya barang aktif, sama dengan laporan.
- Kupon 0; metode bayar dan jatuh tempo pembelian null, karena belum dicatat.
- `sales.updated_at` hanya berubah saat void atau retur (model menolak perubahan lain), jadi cukup untuk sinkron. Indeks `updated_at, id` ditambahkan.
- Seeder sandbox: data demo kini bertanggal awal dua bulan lalu, agar stok dan saldo awal mendahului transaksi. Anggota demo 21010001 diberi PIN 135790 untuk pembayaran saldo.
- Laporan transaksi API utama kini memuat pembayaran kredit belanja, yang sebelumnya terlewat sejak KB1.

## Perbaikan bridging: celah sinkron dan field USIPA (disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.5.0.

- Jarak aman 5 menit berlaku di semua endpoint sinkron bertahap, termasuk `/members` dan `/loans`: `updated_at` diisi saat baris diubah, tetapi baru terlihat saat transaksinya selesai. Transaksi yang berjalan lebih dari 5 menit masih bisa terlewat.
- `usipa_limit` ada di `/savings/balances`, bukan `/members`: nilainya mengikuti saldo simpanan, dan perubahan saldo tidak mengubah `members.updated_at`. Dengan `as_of`, limit dihitung dari saldo tanggal itu memakai aturan plafon saat ini.
- `insurance_fee` 0 dan `usipa_payment_type` `PG` mengikuti berkas ekspor USIPA (E3). Ini menggantikan usulan K5 (field `null`).

## B3 — pinjaman dan daftar potongan di API bridging (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.4.0. Dikerjakan sebelum K1 terjawab. Jawaban yang disetujui: hanya pinjaman cair, kredit belanja ikut di daftar potongan, realisasi periode terbuka disembunyikan, data sandbox lewat alur admin.

- `/loans` hanya `active` dan `paid_off`; `/loans/{number}/installments` untuk pinjaman lain dijawab 404. Sisa pokok = pokok − pokok terbayar; sisa bunga = bunga seluruh jadwal − bunga terbayar (tidak memperhitungkan rumus pelunasan dipercepat).
- Pembayaran pinjaman memperbarui `loans.updated_at` (cache `principal_paid`), jadi `/loans` memakai `updated_at`. `/loan-payments` adalah ledger dan memakai jarak aman 5 menit seperti mutasi simpanan (`SyncCursor::OVERLAP_MINUTES`).
- `/deductions` memakai daftar potongan periode yang tidak dibatalkan (yang terbaru bila ada beberapa). `open` = draf atau sudah direkonsiliasi; `closed` = diposting. Periode tanpa daftar potongan → 404, karena angka resmi hanya ada setelah daftar dibuat.
- Seeder sandbox membuat user `pengurus.sandbox` (nonaktif, tanpa password) sebagai pembuat pinjaman dan daftar potongan. Pinjaman dan posting bulan lalu dibuat dengan waktu dan `posting_start_period` dimundurkan sementara; dilewati bila sudah ada daftar potongan. Pinjaman hasil impor tidak dibuat di sandbox.

## B2 — simpanan di API bridging (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak bridging 0.3.0. Dikerjakan sebelum K1 terjawab atas keputusan pemilik proyek; endpoint bisa berubah atau dipangkas setelah PUSKOPAD mengonfirmasi kebutuhannya. Jawaban yang disetujui: data anggota di setiap baris, jarak aman 5 menit hanya untuk mutasi, anggota yang sudah keluar tetap ikut di saldo.

- Saldo tanpa `as_of` diambil dari cache `savings_accounts` (angka sama dengan Laporan Simpanan Anggota). Dengan `as_of`, saldo = jumlah mutasi sampai akhir tanggal itu WIB (`SavingsBalances`); karena cache selalu sama dengan ledger (`savings-loan:check`), `as_of` hari ini sama dengan saldo saat ini.
- Saldo dipaginasi dengan kursor per id anggota (`SyncCursor::byId`), bukan `updated_since`, karena saldo adalah posisi, bukan perubahan.
- Mutasi disinkronkan menurut `created_at, id` (ledger tidak punya `updated_at`). `server_time` mutasi dimundurkan 5 menit karena transaksi yang dimulai sebelum permintaan bisa baru ter-commit sesudahnya dengan `created_at` lebih awal. `/members` tidak diubah agar kontrak yang sudah terbit tetap sama.
- Seeder sandbox memberi simpanan pokok pendaftaran, saldo awal wajib (sukarela untuk sepertiga anggota) bertanggal sebulan lalu, setoran sukarela untuk seperlima anggota, dan satu koreksi, agar `as_of` lampau dan baris `reversal` bisa dicoba PUSKOPAD.

## B1 — fondasi API bridging (rencana disetujui pemilik proyek, 2026-12-22)

Kontrak API utama 0.20.0; kontrak bridging 0.1.0 (`docs/CHANGELOG-BRIDGING.md`).

**Token dan klien**
- Token memakai Sanctum (`personal_access_tokens`, migrasinya disalin dari paket). Pemilik token adalah `IntegrationClient`, bukan `User`.
- Middleware bridging hanya menerima token milik klien integrasi yang aktif. Token milik user dan cookie sesi frontend tidak berlaku di `/api/bridging/v1`.
- API frontend tetap memakai sesi. Grup `bridging` tidak memakai sesi, cookie, atau CSRF.
- Bentuk token mengikuti Sanctum: `<id>|<prefix><acak>`. Prefix lingkungan (`rstdev_`/`rstprod_`) berada **setelah** ID, bukan di awal teks. Pemanggil mengirim teks utuh.
- Masa berlaku bawaan 365 hari (`BRIDGING_TOKEN_TTL_DAYS`), dengan batas 1–730 hari saat dibuat. Token tanpa cakupan boleh dibuat (token pemantau untuk `/ping`).
- Klien dicabut (`status: revoked`): semua tokennya dihapus. Mengaktifkan kembali klien tidak menghidupkan token lama; token baru harus dibuat. Klien yang dicabut tidak bisa diberi token.
- Cakupan: `members`, `savings`, `loans`, `deductions`, `store`, disimpan sebagai ability `bridging:<cakupan>`. Cakupan data pribadi tidak dibuat (K4: tidak dikirim).

**Pengamanan** (urutan middleware grup `bridging`)
1. Request ID.
2. Log akses.
3. Saklar `BRIDGING_ENABLED` (bawaan `false`): 503 `INTEGRATION_DISABLED`.
4. Token: 401 `INTEGRATION_UNAUTHENTICATED`.
5. IP: 403 `INTEGRATION_FORBIDDEN_IP`. Daftar IP kosong berarti semua ditolak.
6. Throttle per klien (`BRIDGING_RATE_PER_MINUTE`, 60).
7. Cakupan per endpoint: 403 `INTEGRATION_SCOPE_MISSING`.

- IP dicocokkan dengan `IpUtils::checkIp` (IPv4/IPv6, CIDR). Di production, CIDR `/0` (`0.0.0.0/0`, `::/0`) ditolak saat disimpan, baik lewat API maupun command.
- Log akses mencatat setiap panggilan, termasuk yang ditolak. Panggilan tanpa token sah dicatat dengan klien kosong. Yang dicatat: metode, path, query string, status, jumlah baris (diisi endpoint data mulai B2), durasi, IP, dan `X-Request-Id`. Header tidak dicatat. Log dihapus setelah `BRIDGING_LOG_KEEP_DAYS` (365) oleh `bridging:prune-logs`, yang dijadwalkan setiap hari pukul 03.00 WIB.
- **Perubahan dari rencana:** log akses dilihat lewat `GET /integration-access-logs` (semua klien, dengan filter `integration_client_id` dan `unauthenticated`), bukan `GET /integration-clients/{id}/access-logs`. Alasannya, panggilan tanpa token sah tidak punya klien, sehingga tidak akan terlihat di jalur per klien.

**Kontrak dan dokumentasi**
- Kontrak bridging didaftarkan lewat `Scramble::registerApi('bridging')` dan diekspor ke `docs/bridging-openapi.json`. CI memeriksa berkas ini seperti `openapi.json`.
- Respons 401/403/429/503 dari middleware ditambahkan ke setiap operasi lewat transformer, karena Scramble tidak membacanya dari middleware.
- Dokumentasi interaktif `/docs/bridging` memakai gate `viewApiDocs`, jadi tertutup di prod.
- `composer openapi` kini memakai `memory_limit=1G`. Dengan batas bawaan 128M, ekspor berhenti diam-diam tanpa pesan dan tanpa menulis berkas.
## KB1 — kredit belanja potong gaji (rencana disetujui pemilik proyek, 2026-12-22)

Kontrak API 0.21.0. Rencana dan jawaban tujuh pertanyaan ada di `docs/RENCANA-KREDIT-BELANJA.md`.

**Limit**
- Limit efektif = batas khusus anggota (`members.credit_limit`) → batas pangkat (`ranks.credit_limit`) → `STORE_CREDIT_DEFAULT_LIMIT` (bawaan 0). Nilai 0 di level mana pun berarti tidak boleh kredit; null berarti ikut level berikutnya.
- Terpakai = sisa **pokok** kredit berjalan yang belum dibayar. Jasa tidak mengurangi limit.
- Batas kredit kelipatan Rp 1.000, paling besar Rp 100.000.000. Perubahan batas tercatat di audit log.

**Persetujuan dan pembayaran**
- QR tagihan yang sudah ada dipakai ulang dengan kolom `type`. Membuat tagihan baru hanya membatalkan tagihan menunggu milik kasir itu yang **jenisnya sama**, sehingga kasir bisa menyiapkan QR saldo dan QR kredit untuk satu transaksi.
- Saat menyetujui, seluruh nominal tagihan menjadi kredit. Bagian belanja yang tidak dikredit dibayar dengan metode lain di `POST /sales`.
- Limit dan tunggakan diperiksa dua kali: saat anggota menyetujui dan saat kasir menyelesaikan penjualan (baris anggota dikunci). Pemeriksaan kedua menangkap dua kredit yang disetujui bersamaan di dua kasir.
- Pembayaran saldo dan kredit dalam satu penjualan harus milik anggota yang sama.
- `sale_payments.method` mendapat nilai `credit`. Constraint baru `sale_payments_credit_check` mewajibkan `pos_bill_id` untuk pembayaran kredit.
- Nomor kredit `KRD-YYMM-0001`, berurutan per bulan.

**Jadwal**
- Jasa per bulan = pokok × `STORE_CREDIT_SERVICE_RATE_BP`, dibulatkan seperti bunga pinjaman. Persen jasa disalin ke kredit saat dibuat.
- Pokok dibagi dengan aturan pinjaman: dibulatkan ke atas ke `LOAN_PRINCIPAL_ROUNDING`, selisihnya di angsuran terakhir. Nominal yang terlalu kecil untuk dibagi ke tenor itu ditolak.
- Angsuran pertama = `SavingsLoanPeriods::firstInstallment()` (periode potong gaji pertama yang daftarnya belum dibuat). Tunggakan memakai batas yang sama dengan pinjaman (`overdueCutoff`).
- KB1 belum memotong angsuran dari gaji; pemotongan dibuat di KB2. Fitur sebaiknya baru dibuka untuk anggota bersamaan dengan KB2 (limit bawaan 0 menjaga hal ini).

**Void/retur**
- Penjualan berkredit yang di-void/diretur membatalkan kreditnya (`status: cancelled`, `sale_reversal_id`, `cancelled_at`). Tidak ada uang keluar untuk bagian kredit; `sale_reversals.credit_cancelled` mencatat nominalnya.
- Retur kredit yang angsurannya sudah dibayar diatur di KB2 (ditolak).

**Laporan**
- Kolom "Kredit" pada rekap belanja anggota dan rekap bulanan kini berisi pembayaran `credit`. Kupon tetap 0.
- Perbaikan yang ditemukan saat pengujian: rumus jasa di rekap belanja anggota melakukan pengurangan tak bertanda (unsigned), sehingga gagal untuk barang yang dijual di bawah harga beli. Kini `quantity` juga di-cast ke signed.

## KB2 — kredit belanja di potong gaji (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak API 0.22.0. Jawaban yang disetujui: kolom `kredit_belanja` ditambahkan di daftar potongan, tidak ada pelunasan sekaligus, retur kredit yang sudah dibayar ditolak.

**Daftar potongan dan alokasi**
- Angsuran kredit berjalan untuk periode itu yang belum dibayar ikut snapshot daftar potongan (tabel `savings_loan_posting_credit_installments`). `total_potong` = simpanan wajib + angsuran pinjaman + angsuran kredit. Format realisasi tidak berubah.
- Alokasi: simpanan wajib, lalu angsuran pinjaman utuh satu per satu, lalu angsuran kredit utuh satu per satu. Angsuran yang tidak tertutup gagal potong; angsuran berikutnya yang lebih kecil tetap boleh tertutup oleh sisa potongan (aturan yang sama dengan pinjaman).
- Batas "tidak cocok" (terpotong > tagihan) memakai tagihan yang kini termasuk kredit.
- Angsuran kredit yang sudah dibayar tunai atau kreditnya dibatalkan sejak daftar dibuat dilewati (`skipped`); nominalnya menjadi dana belum teralokasi. Perubahan sesudah realisasi diunggah membuat posting ditolak `IMPORT_STALE` sampai realisasi diunggah ulang.
- Posting mencatat satu pembayaran `payroll_deduction` per kredit, menandai angsuran dibayar, memperbarui `principal_paid`, dan mengubah kredit menjadi `paid_off` setelah angsuran terakhir. Angsuran gagal potong menyimpan alasannya di `deduction_failure`.
- Tunggakan kredit tidak ikut daftar bulan berikutnya (sama dengan pinjaman); dibayar tunai.

**Pembayaran tunai**
- `POST /store-credits/{id}/installments/pay` (admin, `Idempotency-Key`) membayar angsuran tertua yang belum dibayar, satu per panggilan, termasuk angsuran yang belum jatuh tempo. Dicatat di audit log `store_credit.installment_paid`.
- `store_credit_payments` adalah ledger: tidak dapat diubah atau dihapus. `principal_paid` adalah cache yang diperbarui dalam transaksi yang sama.

**Void/retur**
- Penjualan berkredit yang sudah ada angsuran dibayar ditolak `STORE_CREDIT_HAS_PAYMENTS` (409); pengembaliannya diselesaikan di luar sistem.

## KB3 — laporan dan impor kredit belanja (rencana disetujui pemilik proyek, 2026-12-23)

Kontrak API 0.23.0. Jawaban yang disetujui: template CSV buatan sendiri (belum ada contoh ekspor PUSKOPAD), tunggakan lama langsung menunggak, limit tidak diperiksa saat impor, laporan macet hanya posisi hari ini, kwitansi angsuran ikut KB3.

**Laporan**
- Semua laporan kredit memakai posisi saat laporan dibuat dan hanya untuk admin. Tunggakan memakai batas yang sama dengan potong gaji (`SavingsLoanPeriods::overdueCutoff`).
- Limit: hanya anggota aktif. Terpakai = pokok angsuran kredit berjalan yang belum dibayar (sama dengan limit di kasir); sisa limit tidak pernah negatif.
- Angsuran macet: "No Transaksi" diisi nomor kredit PUSKOPAD bila ada, selain itu nomor kredit sistem. Sisa keseluruhan berulang di setiap bulan menunggak, jadi tidak dijumlah di baris total tabel; ringkasan menjumlah sisa tiap kredit sekali.
- Pelanggan: anggota dengan kredit berjalan atau lunas (kredit dibatalkan tidak dihitung). Jumlah transaksi = jumlah kredit. Status Menunggak bila ada tunggakan, Lancar bila masih ada sisa tanpa tunggakan, Lunas bila tidak ada sisa.
- Kartu angsuran memakai format dokumen laporan yang sama (kop, tanda tangan pengurus). Kwitansi menghitung sisa hutang sesudah pembayaran itu, sehingga kwitansi lama tetap menunjukkan sisa saat itu.

**Impor kredit lama**
- Kolom: `no_anggota, no_kredit_lama (opsional), tanggal_kredit, nominal, tenor, jasa_persen, periode_angsuran_pertama, angsuran_terbayar, sisa_pokok`. Pembagian pokok dan jasa sama dengan impor pinjaman berjalan; jasa flat dari nominal.
- Tenor 1–60 bulan (tidak dibatasi pilihan tenor kredit baru, karena kredit lama bisa memakai aturan lama). Satu anggota boleh punya beberapa kredit lama.
- `store_credits.sale_id` kini boleh null untuk kredit impor; `legacy_number` unik; `created_at` = tanggal kredit. Nomor kredit `KRD-L{batch}-{baris}`.
- Angsuran terbayar dicatat sebagai satu pembayaran `migration` atas nama admin yang meng-commit. Commit wajib total kontrol sisa pokok dan berkas tanpa baris bermasalah.

## Uji beban backend (rencana disetujui pemilik proyek, 2026-12-23)

Hasil dan temuan di `docs/UJI-BEBAN.md`. Kode aplikasi tidak diubah.

- Target yang disetujui: p95 baca < 500 ms, p95 transaksi < 1.500 ms, 5xx < 0,1%, nol pelanggaran data. Login dinilai terpisah karena hash password sengaja lambat.
- Dijalankan lokal dengan 10 worker (sama dengan `pm.max_children` di panduan deployment) dan 24 worker sebagai pembanding. Hasil lokal bukan angka kapasitas produksi.
- k6 dipasang portabel di luar proyek; tidak ada dependensi baru. `LoadTestSeeder` menolak berjalan di luar `APP_ENV=load` dan database `koperasi_load` di 127.0.0.1:3317.
- Skenario G (kode bayar serentak) ditambahkan setelah deadlock ditemukan, supaya perbaikannya nanti dapat dibuktikan.

**Perbaikan temuan 1, 2, dan 4 (disetujui pemilik proyek, 2026-12-24)**
- Config hanya boleh berisi nilai biasa (bukan objek), karena deployment memakai `config:cache`.
- Membuat kode bayar mengunci baris anggota dan berjalan `READ COMMITTED` dengan percobaan ulang. Kontrak API tidak berubah.
- `BusinessException` berstatus di bawah 500 tidak masuk log aplikasi. Kejadian yang perlu ditelusuri dicatat di audit log.

## G1 — gladi perpindahan data (rencana disetujui pemilik proyek, 2026-12-24)

Panduan: `docs/PERPINDAHAN-DATA.md`. Kontrak API tidak berubah.

- Berkas contoh di `docs/contoh/perpindahan` dipakai langsung oleh `MigrationRehearsalTest`, sehingga contoh dan kode tidak bisa berbeda.
- `migration:check` hanya membaca. Kode keluar gagal hanya untuk selisih terhadap total kontrol atau ledger; hal yang butuh penilaian (tunggakan, anggota tanpa simpanan) ditampilkan sebagai catatan.
- NRP dibaca sama di semua berkas (termasuk potong gaji): spasi di mana pun dibuang.
- NRP 18 digit berakhiran `000` ditolak di impor anggota, karena Excel membulatkan angka di atas 15 digit. Nomor urut NIP dimulai dari 001. Bila memang ada, anggota itu didaftarkan lewat formulir.
- ID Pelanggan USIPA, nomor pinjaman lama, dan nomor kredit lama tidak membedakan huruf besar/kecil, sama dengan indeks unik MySQL. Nomor pinjaman lama yang sudah pernah diimpor ditolak.
- Kredit lama tanpa nomor ditolak bila anggota, tanggal, nominal, dan tenornya sama dengan kredit yang sudah diimpor. Dua kredit kembar dalam satu berkas tetap diterima.
- Periode angsuran pertama menerima `07/2026` dan `2026-7`, sama seperti berkas potong gaji.
- `savings-loan:check` kini juga memeriksa pembayaran kredit belanja.
- Mutasi impor tetap dicatat pada waktu impor, bukan tanggal cut-off, karena itu waktu sebenarnya data masuk ke ledger.

## Perbaikan bridging (disetujui pemilik proyek, 2026-12-25)

Kontrak bridging 0.8.1, kontrak API 0.27.0.

- **Panggilan yang ditolak dibatasi per IP.** Throttle per klien (B1 nomor 6) baru berlaku setelah token dan IP lolos, sehingga panggilan bertoken salah tidak terbatas dan semuanya masuk log akses. `LimitRejectedCalls` dipasang sebelum log akses dan menghitung jawaban 401, 403, dan 503.
- Batasnya sama dengan `BRIDGING_RATE_PER_MINUTE`, tanpa pengaturan baru. Panggilan yang berhasil tidak dihitung.
- **Yang ditahan tidak masuk log akses.** Penolakan sebelum batas tercapai tetap tercatat, jadi sumbernya masih terlihat. Ini mengubah B1 ("mencatat setiap panggilan").
- **Risiko:** klien sah yang satu IP dengan pengirim panggilan salah ikut tertahan paling lama satu menit. Bila ada proxy dan `trustProxies` belum diatur, semua pemanggil terbaca sebagai satu IP, jadi pengaturan itu wajib sebelum API dibuka (`docs/DEPLOYMENT.md` §5.4).
- **Token ditandai 30 hari sebelum habis** (`expires_soon`), lebih awal dari jadwal rotasi 14 hari. Tidak ada email atau notifikasi, karena aplikasi belum punya jalur pengiriman.
- **Unit kerja** tidak diberi endpoint master, karena bukan data USIPA. Perilaku sinkronnya cukup dicatat di kontrak.

## Sandbox siap diakses PUSKOPAD (disetujui pemilik proyek, 2026-12-25)

Ditemukan saat memasang instans dev tiruan dari clone baru menurut `DEPLOYMENT.md` §12.

- `bridging:sandbox-reset` menolak bila `ADMIN_PASSWORD` kosong, sebelum `migrate:fresh`. Sebelumnya database sudah kosong ketika seeder admin gagal.
- `/docs/api` tertutup di luar `APP_ENV=local`. Instans dev bisa dibuka siapa pun, sedangkan halaman itu memuat seluruh API internal; tim frontend memakai `openapi.json` di repo.
- Data sandbox tetap relatif terhadap bulan reset. Reset awal bulan dan token barunya dicatat di panduan, bukan diotomatiskan, karena token harus diserahkan orang lewat saluran aman.
- Kontrak bridging tetap 0.8.1. 405 `METHOD_NOT_ALLOWED` memang sudah dikirim server dan hanya ditambahkan ke tabel error.

## Keamanan login (disetujui pemilik proyek, 2026-12-25)

Kontrak API 0.28.0. NRP dikenal luas karena juga dipakai untuk login SIMRS.

- **NRP tetap menjadi username; tidak ada halaman ganti username.** Username bukan rahasia, dan NRP adalah kunci pencocokan potong gaji, impor, dan laporan.
- **Login gagal dibatasi per IP**, 60 per 10 menit (`LOGIN_FAILURES_PER_IP`), untuk menahan satu password yang dicoba ke banyak NRP. Login berhasil tidak dihitung. **Risiko:** bila seluruh RS keluar lewat satu IP publik, orang yang sengaja gagal 60 kali menahan login semua orang di RS paling lama 10 menit. Yang sudah masuk tidak terganggu.
- **Login gagal dibatasi per akun**, 60 per 10 menit dari semua IP. Angkanya di atas 50 (5 per menit × 10), supaya satu IP saja tidak bisa menahan akun orang lain. Penyerang dengan dua IP atau lebih masih bisa; jedanya paling lama 10 menit dan bukan kunci permanen.
- **Username harus sama persis, selain besar/kecil huruf.** Kolom username menyamakan angka lebar penuh (`１`) dengan `1`, sehingga sebelumnya batas 5 per menit bisa dilewati dengan mengganti bentuk angkanya. Bentuk seperti itu kini dijawab sebagai username tidak dikenal.
- **Password pilihan sendiri** ditolak bila memuat NRP/username atau berupa kata umum yang ditambah angka. Daftar katanya pendek dan ada di `PasswordRules`; pemeriksaan ke layanan luar (`uncompromised`) tidak dipakai agar tidak ada data password yang keluar dari server. Password lama dan password dari seeder tidak diperiksa.
- **Audit** `auth.login_limited` dicatat sekali saat batas tercapai, bukan untuk setiap kegagalan, agar log tidak bisa dibanjiri. Untuk akun, username ikut dicatat (0.28.1), karena ID akun saja tidak memberi tahu pengurus siapa yang dicoba. Untuk IP, username tidak dicatat karena yang dicoba bisa banyak.
- **Password yang sama dengan SIMRS tidak bisa dideteksi.** Frontend menampilkan peringatan di halaman ganti password dan slip.

## P1 — password anggota massal (rencana disetujui pemilik proyek, 2026-12-24)

- **Password acak, bukan NRP atau tanggal lahir.** Pola seperti itu bisa ditebak rekan kerja, padahal anggota yang baru masuk membuat PIN saldo sendiri tanpa pemeriksaan lain.
- **Masa berlaku 30 hari** (`MEMBER_PASSWORD_DAYS`) untuk semua password sementara anggota, dengan alasan yang sama. Akun staf tidak dibatasi. Password yang terbit sebelum fitur ini tidak punya batas.
- Pesan kedaluwarsa hanya muncul bila passwordnya benar, sama seperti `ACCOUNT_INACTIVE`.
- **Paling banyak 50 anggota per permintaan.** Satu hash bcrypt 181 ms di komputer pengembangan, jadi sekitar 9 detik. Tidak memakai queue, karena password asli harus disimpan di suatu tempat sampai diambil.
- **Password asli hanya ada di respons.** Tidak disimpan di database, log, audit, atau berkas di server. Slip dicetak oleh frontend.
- **Akun yang sudah mengganti password tidak pernah tersentuh** penerbitan massal, juga dengan `reissue`. Untuk itu tetap ada reset satu per satu.
- Password sementara yang sudah kedaluwarsa boleh diterbitkan lagi tanpa `reissue`, karena slip lamanya sudah tidak berlaku.
- Hash dihitung sebelum transaksi, lalu syaratnya diperiksa ulang di bawah kunci baris. Dua admin yang menerbitkan bersamaan tidak menghasilkan dua slip untuk satu anggota (test konkurensi).
- **Karakter:** huruf kecil dan angka tanpa `0/o`, `1/l/i`. Tanpa huruf besar, karena `c/C` dan `s/S` juga sulit dibedakan di kertas. 31 karakter × 10 tetap jauh di luar jangkauan tebakan dengan batas 5 percobaan login per menit.

## Belum diputuskan / diketahui terbuka
- **Persen jasa dan batas kredit belanja per pangkat** (KB1) perlu ditetapkan pengurus. Sampai ada keputusan, jasa 0 dan batas bawaan 0.
- **Rumus pelunasan dipercepat** (lihat M9a) perlu dikonfirmasi pengurus.
- **Simpan pinjam anggota yang keluar:** pengembalian simpanan dan pelunasan pinjaman saat anggota berhenti belum diatur. Simpanan tidak dapat ditarik lewat sistem.
- **Pesan validasi** baru diterjemahkan untuk aturan yang dipakai sampai M1. Frontend tetap sebaiknya memakai `code` dan nama field, bukan teks pesan.
- **Sesi anggota nonaktif** hanya dicabut bila `SESSION_DRIVER=database`. Pilihan driver sesi produksi perlu diputuskan.
- **Error bisnis per endpoint** (mis. `INVALID_CREDENTIALS`) ditulis di deskripsi endpoint di `openapi.json`, belum sebagai respons terstruktur, karena Scramble tidak dapat membaca status dinamis `BusinessException`.
- **Saldo anggota yang keluar** (keputusan terbuka #8): belum ada aturan pencairan atau pemindahan; saldo tetap tercatat dan tidak bisa dipakai selama anggota nonaktif.
