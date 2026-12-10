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

## Belum diputuskan / diketahui terbuka
- **Pesan validasi masih berbahasa Inggris.** `APP_LOCALE=id`, tetapi file terjemahan `lang/id` belum ada. Pilihannya: menulis sendiri, atau memakai paket terjemahan (perlu persetujuan dependensi). Frontend sebaiknya memakai `code` dan nama field, bukan teks pesan.
- **Error bisnis per endpoint** (mis. `INVALID_CREDENTIALS`) ditulis di deskripsi endpoint di `openapi.json`, belum sebagai respons terstruktur, karena Scramble tidak dapat membaca status dinamis `BusinessException`.
