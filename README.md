# Koperasi Soepraoen API

REST API untuk aplikasi Koperasi Soepraoen, tahap 1: unit toko (kasir, stok, saldo anggota, belanja online) dan simpan pinjam.
Spesifikasi lengkap ada di [docs/spec.md](docs/spec.md). Asumsi dan keputusan dicatat di [docs/ASUMSI.md](docs/ASUMSI.md); perubahan kontrak API di [docs/CHANGELOG-API.md](docs/CHANGELOG-API.md).

Status: **Milestone 9b** selesai: fondasi, anggota dan produk, stok, kasir, saldo, QRIS, pesanan online, potong gaji, laporan, backup, panduan deployment, serta simpan pinjam. Proses simpan pinjam dijelaskan di [docs/SIMPAN-PINJAM.md](docs/SIMPAN-PINJAM.md).

## Stack

- PHP 8.3, Laravel 13, MySQL 8.4 (CI dan produksi)
- Laravel Sanctum mode SPA (cookie sesi + CSRF), `spatie/laravel-permission` (peran `admin`, `kasir`, `anggota`)
- Scramble untuk `openapi.json`, Pest untuk test, Larastan level 8, Laravel Pint

## Menjalankan di lokal

Prasyarat: PHP 8.3 (ekstensi `pdo_mysql`, `mbstring`, `intl`, `bcmath`), Composer, MySQL 8.x.

Di Windows dengan WAMP, PHP 8.3 ada di `C:\wamp64\bin\php\php8.3.14`. Pastikan `php -v` menampilkan 8.3 (atur PATH bila masih 7.4), lalu nyalakan layanan MySQL dari menu WAMP.

1. Buat dua database (utf8mb4): `koperasi` untuk pengembangan dan `koperasi_test` untuk test.
2. Siapkan proyek:

   ```bash
   composer install
   cp .env.example .env
   php artisan key:generate
   ```

3. Isi `.env`: kredensial `DB_*`, dan `ADMIN_PASSWORD` untuk akun admin pertama.
4. Jalankan migrasi dan seeder (membuat tiga peran, akun admin, serta master pangkat dan satker dari USIPA), lalu server:

   ```bash
   php artisan migrate --seed
   php artisan serve
   ```

API tersedia di `http://localhost:8000/api/v1`. Dokumentasi interaktif tersedia di `http://localhost:8000/docs/api` (hanya saat `APP_ENV=local`).

## Pemeriksaan kualitas

Jalankan semuanya sebelum menyatakan pekerjaan selesai:

```bash
composer test      # Pest (memakai database MySQL koperasi_test)
composer lint      # Pint --test   (perbaiki otomatis: composer format)
composer analyse   # Larastan level 8
composer openapi   # perbarui openapi.json, lalu commit
```

Saat merilis kontrak baru, perbarui versi di `config/scramble.php` (`info.version`) dan tambahkan entri di `docs/CHANGELOG-API.md`; `OpenApiTest` memastikan keduanya sama. Test yang sama gagal bila ada respons sukses yang skemanya tidak lengkap (mis. larik tanpa tipe isi). Lengkapi dengan anotasi `@var` pada kunci larik, atau `#[Response]` untuk status yang ditentukan saat berjalan.

Test memakai MySQL, bukan SQLite, karena test konkurensi butuh penguncian baris (`lockForUpdate`).

- Suite `Feature` berjalan di dalam transaksi (`RefreshDatabase`).
- Suite `Concurrency` (`tests/Concurrency`) menjalankan beberapa proses PHP sungguhan secara bersamaan, sehingga datanya di-commit (`DatabaseMigrations`). Suite ini lebih lambat; jalankan sendiri dengan `vendor/bin/pest tests/Concurrency`.

## Foto produk

Foto disimpan di disk `public` (`storage/app/public/products/{id}`). Jalankan sekali di setiap mesin:

```bash
php artisan storage:link
```

## Impor CSV

Urutan dan persiapan memindahkan data dari sistem lama: [docs/PERPINDAHAN-DATA.md](docs/PERPINDAHAN-DATA.md).

Admin mengunggah CSV, memeriksa pratinjau, lalu commit. Tidak ada data yang disimpan sebelum commit, dan hanya baris valid yang diproses.

- Pemisah `,` atau `;` dideteksi otomatis (Excel berbahasa Indonesia menyimpan dengan `;`). BOM UTF-8 dan Windows-1252 diterima.
- Nama kolom tidak peka huruf besar/kecil; spasi diganti `_`. Maksimal 5.000 baris dan 2 MB per berkas.
- Nilai rupiah boleh ditulis `Rp 15.000` atau `15000`. Tanggal: `2024-03-01`, `01/03/2024`, atau `01-03-2024`.

**Produk** (`POST /api/v1/imports/products`)

| Kolom | Wajib | Keterangan |
|---|---|---|
| `sku` | ya | Unik; SKU yang sudah ada ditolak (impor hanya membuat produk baru) |
| `nama` | ya | |
| `kategori`, `satuan` | ya | Nama; dibuat otomatis bila belum ada, ditolak bila nonaktif |
| `harga_beli`, `harga_jual` | ya | Rupiah bulat; harga jual minimal 100 |
| `barcode` | tidak | 8–13 digit; beberapa barcode dipisah `\|` |
| `stok_awal` | tidak | Dicatat sebagai mutasi `opening_stock` |
| `stok_minimum` | tidak | |

**Anggota** (`POST /api/v1/imports/members`)

| Kolom | Wajib | Keterangan |
|---|---|---|
| `no_anggota` | ya | NRP/NIP/No Anggota USIPA, 1–18 angka; menjadi username login |
| `nama` | ya | Huruf, spasi, titik, koma, apostrof, tanda hubung; 3–100 karakter |
| `unit_kerja` | ya | Nama; dibuat otomatis bila belum ada |
| `tanggal_bergabung` | ya | Tidak boleh di masa depan |
| `no_hp` | tidak | `08…` atau `+62…`, 10–13 digit |
| `potong_gaji` | tidak | Kelipatan 1.000, maksimal 2.000.000 |
| `status` | tidak | `aktif` (default) atau `nonaktif` |
| `id_pelanggan_usipa` | tidak | ID Pelanggan USIPA; unik |
| `pangkat` | tidak | Nama pangkat; harus ada di master pangkat (`/api/v1/ranks`) |
| `satker` | tidak | Nama satker; harus ada di master satker (`/api/v1/satkers`) |
| `status_keanggotaan` | tidak | `aktif` (default), `mutasi`, `pensiun`, atau `meninggal dunia` (akun ikut nonaktif) |

Akun anggota hasil impor belum memiliki password. Admin menerbitkan password sementara untuk paling banyak 50 anggota sekaligus lewat `POST /api/v1/members/issue-passwords`, atau satu per satu lewat `POST /api/v1/members/{id}/reset-password`. Password itu berlaku 30 hari (`MEMBER_PASSWORD_DAYS`) dan wajib diganti saat pertama masuk.

CI (GitHub Actions, `.github/workflows/ci.yml`) menjalankan keempatnya. CI gagal bila `openapi.json` yang di-commit tidak sama dengan hasil ekspor dari kode.

## Stok

Stok produk adalah jumlah baris `stock_movements`. Kolom `products.stock_on_hand` hanya cache yang diperbarui dalam transaksi yang sama, dan baris mutasi tidak pernah diubah atau dihapus. Stok masuk dan keluar hanya lewat:

- stok awal dari impor produk;
- pembelian (`POST /api/v1/purchases`) dan void-nya;
- penyesuaian dengan alasan (`POST /api/v1/products/{id}/stock-adjustments`);
- konfirmasi opname (`/api/v1/stocktakes`);
- penjualan kasir (`sale_out`) serta void/retur-nya (`sale_return_in`).

Untuk memeriksa bahwa cache stok cocok dengan jumlah mutasi (hanya membaca; keluar dengan kode gagal bila ada selisih):

```bash
php artisan stock:check
```

Nomor pembelian dan opname berurutan per hari menurut zona waktu toko (`config/koperasi.php`, Asia/Jakarta).

## Kasir (POS)

Alur kasir tunai:

1. `POST /api/v1/shifts` dengan kas awal. Satu pengguna hanya punya satu shift terbuka.
2. `POST /api/v1/sales/preview` untuk menghitung subtotal, diskon, dan total dari harga saat ini.
3. `POST /api/v1/sales` dengan header `Idempotency-Key` (mis. UUID baru per transaksi). Jumlah pembayaran harus sama dengan total hitungan server. Mengirim ulang dengan key yang sama tidak menggandakan transaksi.
4. `GET /api/v1/sales/{id}/receipt` untuk data struk.
5. `POST /api/v1/shifts/{id}/close` dengan hitungan kas fisik; server menghitung kas seharusnya dan selisih, lalu menghapus keranjang tertahan.

Diskon di atas batas, void, dan retur butuh otorisasi admin: kasir mengirim `supervisor: { username, password }` milik admin. Pengaturan ada di `.env`:

| Variabel | Default | Arti |
|---|---|---|
| `POS_MAX_DISCOUNT_PERCENT` | 10 | Diskon maksimal tanpa otorisasi admin (persen subtotal) |
| `POS_RETURN_DAYS` | 7 | Batas hari retur sejak transaksi |
| `STORE_COOPERATIVE_NAME`, `STORE_NAME`, `STORE_ADDRESS`, `STORE_PHONE`, `STORE_EMAIL` | — | Identitas koperasi di struk dan kop laporan |

Nomor struk `TRX-YYYYMMDD-0001` berurutan per hari (WIB) dan aman terhadap beberapa kasir sekaligus.

## Saldo anggota

Saldo hanya untuk belanja: tidak ada top-up tunai/online dan tidak ada penarikan. Saldo adalah jumlah baris `wallet_transactions`; `wallets.balance` hanya cache. Mutasi hanya ditulis oleh `WalletLedger` dan tidak pernah diubah atau dihapus.

Anggota membuat PIN 6 digit di aplikasi (`PUT /api/v1/me/wallet/pin`). Kasir tidak pernah memasukkan PIN anggota. Ada dua cara bayar:

- **Kode bayar:** anggota memasukkan PIN (`POST /api/v1/me/pay-tokens`) dan menunjukkan kode 12 digit. Kasir menebusnya (`POST /api/v1/pay-tokens/claim` dengan `amount_due`), lalu membuat penjualan dengan pembayaran `{ method: "wallet", amount: wallet_amount, pay_token_id }` ditambah tunai untuk sisanya.
- **QR tagihan:** kasir membuat tagihan (`POST /api/v1/pos-bills`), anggota memindai dan menyetujui dengan PIN, kasir memantau `GET /api/v1/pos-bills/{id}` sampai `authorized`, lalu membuat penjualan dengan `pos_bill_id`.

Saldo baru dipotong saat penjualan dibuat. Void/retur mengembalikan saldo otomatis.

Saldo awal dari sistem lama diimpor lewat `POST /api/v1/imports/opening-balances`:

| Kolom | Wajib | Keterangan |
|---|---|---|
| `no_anggota` | ya | Anggota harus sudah ada dan belum punya saldo awal |
| `saldo` | ya | Rupiah bulat, 0–1.000.000.000; 0 dilewati |
| `tanggal_cutoff` | ya | Tanggal saldo di sistem lama; tidak boleh di masa depan |

Commit wajib `{ "control_total": <total saldo menurut sistem lama> }` dan ditolak bila ada baris bermasalah atau total berbeda.

Pemeriksaan cache saldo terhadap ledger (keluar dengan kode gagal bila ada selisih):

```bash
php artisan wallet:check
php artisan savings-loan:check   # simpanan, pembayaran pinjaman, dan kredit belanja
php artisan migration:check      # hasil impor data lama terhadap total kontrol, plus ketiga pemeriksaan ledger
```

| Variabel | Default | Arti |
|---|---|---|
| `WALLET_PIN_LOCK_MINUTES` | 15 | Lama kunci setelah 5 kali PIN salah |
| `WALLET_PAY_TOKEN_TTL_SECONDS` | 60 | Masa berlaku kode bayar |
| `WALLET_POS_BILL_TTL_SECONDS` | 300 | Masa berlaku QR tagihan |
| `WALLET_CLAIM_TTL_SECONDS` | 300 | Batas waktu menyelesaikan penjualan setelah kode ditebus / tagihan disetujui |

## Top-up potong gaji

Satu-satunya cara saldo bertambah dari luar adalah potong gaji bulanan. Admin menjalankan:

1. Pilih periode (`GET /api/v1/salary-topups/periods`), lalu unggah CSV dari keuangan ke `POST /api/v1/salary-topups`. Kolom CSV: `periode, no_anggota, nama, unit_kerja, nominal_potong`.
2. Periksa rekonsiliasi (`GET /api/v1/salary-topups/{id}`) dan baris bermasalah (`.../items?is_valid=0` atau unduh `.../invalid-items.csv`). Baris bermasalah tidak diproses.
3. Konfirmasi dengan `{ funds_received }` dan header `Idempotency-Key`. Saldo baru bertambah di langkah ini.

Ditolak bila dana diterima < total kredit. Setelah dikonfirmasi, periode terkunci. Anggota yang terlewat dimasukkan lewat batch susulan dengan `label`. Satu anggota hanya sekali dikredit per periode. Koreksi setelah konfirmasi lewat penyesuaian saldo.

## Potong gaji simpan pinjam

Terpisah dari top-up saldo belanja. Simpanan wajib dan angsuran pinjaman dipotong dari gaji oleh bagian keuangan, lalu diposting sekali per periode secara berurutan:

1. `GET /api/v1/savings-loan-postings/next` menunjukkan periode berikutnya. `POST /api/v1/savings-loan-postings` `{ period }` menyimpan daftar potongan; unduh `.../deduction-list.csv` untuk bagian keuangan.
2. Unggah realisasi ke `POST .../{id}/realization`. Kolom: `periode, no_anggota, terpotong`, opsional `nama, total_potong, keterangan`.
3. Periksa hasil per anggota (`.../items`, `.../issues`, atau unduh `.../follow-up.csv`).
4. Posting dengan `{ control_total }` (total kolom `terpotong`) dan header `Idempotency-Key`. Angsuran yang gagal potong menjadi tunggakan.

Periode posting pertama diatur lewat `SAVINGS_LOAN_POSTING_START` (`YYYY-MM`; kosong = bulan berjalan).

## Kredit belanja

Anggota membayar belanja di kasir dengan cicilan potong gaji (rencana: `docs/RENCANA-KREDIT-BELANJA.md`):

1. Kasir membuat QR tagihan `POST /api/v1/pos-bills` `{ amount, type: "credit" }`.
2. Anggota memindai, memilih tenor, dan menyetujui dengan PIN (`POST /api/v1/me/pos-bills/{code}/authorize` `{ pin, tenor }`).
3. Kasir menyelesaikan penjualan dengan pembayaran `{ method: "credit", amount, pos_bill_id }`.

Batas kredit diatur per pangkat atau per anggota (`credit_limit`). Untuk yang belum diatur, dipakai `STORE_CREDIT_DEFAULT_LIMIT`. Tenor dan jasa diatur lewat `STORE_CREDIT_TENORS` dan `STORE_CREDIT_SERVICE_RATE_BP`.

Angsuran kredit ikut daftar potong gaji simpan pinjam (kolom `kredit_belanja`), dialokasikan setelah simpanan wajib dan angsuran pinjaman. Tunggakan dibayar tunai lewat `POST /api/v1/store-credits/{id}/installments/pay`.

Laporan (admin, JSON atau `format=csv|xlsx|pdf`): `GET /api/v1/reports/store-credit-limits`, `/reports/store-credit-overdue`, dan `/reports/store-credit-customers`. Kartu angsuran per kredit: `GET /api/v1/store-credits/{id}/card?format=pdf`. Kwitansi pembayaran: `GET /api/v1/store-credit-payments/{id}/receipt`.

Kredit yang masih berjalan di PUSKOPAD diimpor lewat `POST /api/v1/imports/opening-store-credits`:

| Kolom | Wajib | Keterangan |
|---|---|---|
| `no_anggota` | ya | Anggota harus sudah ada; boleh lebih dari satu kredit per anggota |
| `no_kredit_lama` | tidak | Nomor kredit di PUSKOPAD; unik, tidak boleh diimpor dua kali |
| `tanggal_kredit` | ya | Tanggal kredit dibuat; tidak boleh di masa depan |
| `nominal` | ya | Pokok kredit, rupiah bulat |
| `tenor` | ya | 1–60 bulan |
| `jasa_persen` | ya | Jasa flat per bulan dari pokok, mis. `1` atau `1,5` |
| `periode_angsuran_pertama` | ya | `YYYY-MM` |
| `angsuran_terbayar` | ya | Jumlah angsuran yang sudah dibayar; harus kurang dari tenor |
| `sisa_pokok` | ya | Pokok yang belum dibayar |

Jadwal dibentuk ulang dengan rumus kredit belanja; angsuran terbayar dicatat sebagai satu pembayaran `migration`. Angsuran yang belum dibayar dan periodenya sudah lewat langsung menjadi tunggakan. Limit kredit tidak diperiksa. Commit wajib `{ "control_total": <total sisa pokok> }`.

## QRIS (payment gateway)

QRIS dibayar lebih dulu, baru penjualan dibuat:

1. Kasir membuat QRIS untuk sisa tagihan: `POST /api/v1/qris-payments` dengan `{ amount }` dan header `Idempotency-Key`. Respons memuat `qr_string` atau `qr_url` untuk ditampilkan.
2. Kasir memantau `GET /api/v1/qris-payments/{id}` (mis. tiap 2 detik) sampai `paid`. Selama `pending`, server menanyakan status ke gateway. QRIS yang lewat masa berlaku dibatalkan di gateway dan menjadi `expired`.
3. Kasir membuat penjualan dengan pembayaran `{ method: "qris", amount, qris_payment_id }`. Jumlahnya harus sama dengan nominal QRIS. Satu QRIS hanya untuk satu penjualan.

Status `paid` hanya diambil dari gateway. Notifikasi Midtrans masuk ke `POST /api/v1/webhooks/midtrans`. Server memeriksa signature, lalu mengonfirmasi status langsung ke Midtrans. Setiap notifikasi disimpan di `payment_notifications`.

Void/retur penjualan QRIS mengembalikan porsi QRIS secara tunai dari kas shift pemroses. QRIS yang sudah lunas tetapi belum dipakai penjualan muncul di ringkasan shift (`summary.qris_unallocated`).

Di lokal (`PAYMENT_GATEWAY=fake`), lunasi QRIS dengan:

```bash
php artisan payments:simulate <id atau order_id> paid   # atau expired, cancelled, failed
```

| Variabel | Default | Arti |
|---|---|---|
| `PAYMENT_GATEWAY` | `fake` | `fake` (lokal/test, ditolak di production) atau `midtrans` |
| `QRIS_TTL_SECONDS` | 900 | Masa berlaku QRIS |
| `MIDTRANS_SERVER_KEY` | — | Server key Midtrans (sandbox: `SB-Mid-server-...`) |
| `MIDTRANS_IS_PRODUCTION` | `false` | `true` untuk API produksi Midtrans |
| `MIDTRANS_QRIS_ACQUIRER` | `gopay` | Acquirer QRIS Midtrans |

## Pesanan online

Anggota berbelanja dari katalog (`GET /api/v1/catalog/products`). Keranjang disimpan di aplikasi; server menghitung ulang harga saat checkout (`POST /api/v1/me/orders` dengan header `Idempotency-Key`).

Stok tersedia = stok fisik − item pesanan yang masih menahan stok. Reservasi bukan mutasi stok, sehingga stok fisik baru berkurang saat barang diserahkan. Reservasi yang lewat batas langsung lepas tanpa menunggu cron.

| Metode | Saat checkout | Serah terima |
|---|---|---|
| `wallet` | PIN wajib, saldo langsung dipotong, pesanan `paid` | `POST /api/v1/orders/{id}/complete` dengan `pickup_code` |
| `qris` | QR ditampilkan, bayar sebelum batas (30 menit) | sama dengan `wallet` |
| `pay_at_store` | belum dibayar, ambil sebelum batas (120 menit) | `POST /api/v1/sales` dengan `order_id` + `pickup_code` (tanpa `items`) |

Staf memajukan status lewat `POST /api/v1/orders/{id}/status` (`preparing`, `ready_for_pickup`). Kode ambil hanya terlihat di aplikasi anggota.

Pembatalan:
- Anggota boleh membatalkan sebelum pesanan disiapkan, kecuali pesanan QRIS yang sudah dibayar.
- Admin boleh membatalkan dengan alasan.
- Saldo dikembalikan otomatis. QRIS yang sudah dibayar dikembalikan tunai dari shift admin.

Scheduler menandai pesanan yang lewat batas dan membatalkan QRIS-nya di gateway. Jalankan scheduler di server:

```bash
php artisan schedule:work   # atau cron: * * * * * php artisan schedule:run
php artisan orders:expire   # manual
```

| Variabel | Default | Arti |
|---|---|---|
| `ORDER_QRIS_RESERVATION_MINUTES` | 30 | Batas bayar pesanan QRIS |
| `ORDER_PAY_AT_STORE_RESERVATION_MINUTES` | 120 | Batas ambil pesanan bayar di toko |
| `STORE_OPEN_AT`, `STORE_CLOSE_AT` | 07:00, 20:00 | Jam buka (hanya tampilan) |

## Laporan dan ekspor

Semua endpoint `/api/v1/reports/*` khusus admin, dibatasi 30 permintaan per menit:

- `dashboard`
- `sales`, `sales/products`, `sales/transactions`
- `stock`
- `wallets`

Rentang dipilih dengan `range=today|7d|30d|month|custom`. Untuk `custom`, isi juga `from` dan `to` (maksimal 366 hari). Tanggal mengikuti WIB.

- **Penjualan bersih** hanya menghitung transaksi `completed`. Void dan retur ditampilkan terpisah.
- **Laba kotor** = total item − harga beli snapshot × qty.

Tambahkan `format=csv` untuk mengunduh CSV dari:

- laporan di atas, kecuali dashboard;
- kartu stok, daftar shift, dan mutasi saldo (admin maupun anggota);
- riwayat potong gaji dan pesanan.

CSV memakai UTF-8 dengan BOM, koma, dan waktu WIB, maksimal `EXPORT_MAX_ROWS` baris.

`format=xlsx` dan `format=pdf` menghasilkan laporan bergaya PUSKOPAD: kop, judul huruf besar, tabel bernomor, "TOTAL KESELURUHAN", dan tanda tangan. Pengaturannya:

| Variabel | Default | Arti |
|---|---|---|
| `EXPORT_PDF_MAX_ROWS` | 1000 | Batas baris PDF |
| `EXPORT_LOGO_PATH` | — | Logo PNG/JPEG di kop PDF, relatif terhadap `storage/app` (mis. `branding/logo.png`) |
| `EXPORT_CITY` | — | Kota di atas tanggal tanda tangan |
| `EXPORT_SIGNER_TITLE`, `EXPORT_SIGNER_NAME` | Kalak Toko, — | Penanda tangan laporan toko; nama kosong = `( ...... )` |
| `EXPORT_APPROVER_TITLE` | Pengurus Koperasi | Penanda tangan laporan simpan pinjam, saldo, dan audit |

### Berkas impor USIPA

Admin dapat mengunduh berkas untuk diunggah ke fitur Import USIPA (PUSKOPAD). Susunan kolomnya sama dengan template resmi USIPA:

| Endpoint | Berkas | Isi |
|---|---|---|
| `GET /api/v1/exports/usipa/members` | CSV | Anggota baru sejak unduhan terakhir (atau sejak `since=YYYY-MM-DD`) |
| `GET /api/v1/exports/usipa/savings?period=YYYY-MM` | Excel/CSV | Setoran simpanan periode itu, bukan saldo |
| `GET /api/v1/exports/usipa/loans?period=YYYY-MM` | Excel | Pinjaman yang dicairkan periode itu, ditambah sheet Data Anggota |

Setiap unduhan tercatat di audit log (`usipa_export.*`).

### API bridging PUSKOPAD

API baca-saja untuk sistem PUSKOPAD di `/api/bridging/v1`, dengan kontrak terpisah di `docs/bridging-openapi.json` dan `docs/CHANGELOG-BRIDGING.md`.

- Akses memakai token klien integrasi, dibatasi IP dan cakupan.
- Setiap panggilan tercatat di log akses.
- Bawaannya mati (`BRIDGING_ENABLED=false`).
- Klien dan token dikelola admin lewat `/api/v1/integration-clients` atau command `bridging:*` (lihat `docs/DEPLOYMENT.md` §12.4).
- Endpoint: `/ping`, `/members`, `/members/{nrp}`, `/master/ranks`, `/master/satkers`, `/savings/balances`, `/savings/transactions`, `/loans`, `/loans/{number}/installments`, `/loan-installments`, `/loan-payments`, `/deductions`, `/store/{monthly,member-purchases,products-sold,purchases,stocktakes,stock,sales}`, `/store/credits`, `/store/credits/{number}/installments`, `/store/credit-installments`, `/store/credit-payments`, `/store/credit-limits`. Panduan untuk PUSKOPAD: `docs/KONTRAK-INTEGRASI-PUSKOPAD.md`.
- Instans dev: `php artisan bridging:sandbox-reset` mengisi data sintetis dan membuat token sandbox; `scripts/bridging-smoke.sh <base-url> <token>` menguji semua endpoint (§12.5).

## Akun staf dan audit log

Khusus admin.

- **Akun staf** (`/api/v1/users`) hanya untuk peran `admin` dan `kasir`; akun anggota tetap lewat `/members`.
  - Akun baru dan reset password menghasilkan password sementara yang ditampilkan sekali dan wajib diganti saat login.
  - Username tidak dapat diubah.
  - Admin tidak bisa menonaktifkan, menurunkan peran, atau mereset password akunnya sendiri.
  - Selalu tersisa minimal satu admin aktif (`LAST_ADMIN_REQUIRED`).
  - Akun dengan shift terbuka tidak bisa dinonaktifkan (`USER_HAS_OPEN_SHIFT`).
- **Audit log** (`GET /api/v1/audit-logs`, hanya baca) bisa difilter per aksi (persis atau awalan seperti `wallet.`), pengguna, objek, dan tanggal WIB, serta diekspor dengan `format=csv`. `GET /api/v1/audit-logs/actions` mendaftar jenis aksi yang pernah tercatat.

## Operasional

- **Backup harian** dijalankan scheduler pukul 01.00 WIB lewat `php artisan backup:database` (mysqldump + gzip, retensi `BACKUP_KEEP_DAYS`).
- **Uji restore mingguan** lewat `php artisan backup:verify`, ke database sementara.
- **Health check** `/api/v1/health` menampilkan `backup: ok | stale | missing`.
- **Deployment** (Apache, PHP-FPM, cron, supervisor, SSL, `.env` production, restore) dijelaskan di [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).
- **Data contoh** untuk lokal/staging: `php artisan db:seed --class=DemoSeeder`. Ditolak di production.

Di lokal Windows, arahkan `BACKUP_MYSQLDUMP_PATH` dan `BACKUP_MYSQL_PATH` ke `C:\wamp64\bin\mysql\mysql9.1.0\bin\mysqldump.exe` dan `...\mysql.exe`. Test backup otomatis di-skip bila klien tersebut tidak ada.

## Autentikasi (SPA)

Frontend dan API berjalan di domain yang sama, dan autentikasi memakai cookie sesi.

1. `GET /sanctum/csrf-cookie` menyetel cookie `XSRF-TOKEN`.
2. `POST /api/v1/auth/login` dengan `{ "username", "password" }` dan header `X-XSRF-TOKEN` (nilai cookie tadi). Anggota memakai NRP (nomor anggota) sebagai username.
3. Permintaan berikutnya cukup mengirim cookie (`credentials: 'include'`), ditambah header `X-XSRF-TOKEN` untuk metode yang mengubah data.
4. `GET /api/v1/me` mengembalikan profil dan peran. `POST /api/v1/auth/logout` mengakhiri sesi.

5. Akun dengan `must_change_password: true` (anggota baru atau setelah reset oleh admin) hanya dapat memanggil `/me`, `/auth/logout`, dan `POST /api/v1/auth/change-password`. Endpoint lain menjawab 403 `PASSWORD_CHANGE_REQUIRED`.

Saat pengembangan dengan dev server frontend di port lain, daftarkan host-nya di `SANCTUM_STATEFUL_DOMAINS` dan origin-nya di `CORS_ALLOWED_ORIGINS`.

## Format error

Semua error API berbentuk:

```json
{ "message": "Pesan untuk pengguna", "code": "KODE_STABIL", "errors": { "field": ["..."] } }
```

`errors` hanya muncul pada error validasi. Daftar kode ada di `app/Enums/ErrorCode.php` dan di skema `ApiError` pada `openapi.json`.
