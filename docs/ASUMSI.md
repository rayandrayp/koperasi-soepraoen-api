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
  - Login dibatasi 5 percobaan per menit per kombinasi username + IP.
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

## Belum diputuskan / diketahui terbuka
- **Pesan validasi** baru diterjemahkan untuk aturan yang dipakai sampai M1. Frontend tetap sebaiknya memakai `code` dan nama field, bukan teks pesan.
- **Sesi anggota nonaktif** hanya dicabut bila `SESSION_DRIVER=database`. Pilihan driver sesi produksi perlu diputuskan.
- **Error bisnis per endpoint** (mis. `INVALID_CREDENTIALS`) ditulis di deskripsi endpoint di `openapi.json`, belum sebagai respons terstruktur, karena Scramble tidak dapat membaca status dinamis `BusinessException`.
