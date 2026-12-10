# Koperasi Soepraoen API

REST API untuk aplikasi Koperasi Soepraoen, tahap 1 (unit toko): kasir, stok, saldo anggota, dan belanja online.
Spesifikasi lengkap ada di [docs/spec.md](docs/spec.md). Asumsi dan keputusan dicatat di [docs/ASUMSI.md](docs/ASUMSI.md); perubahan kontrak API di [docs/CHANGELOG-API.md](docs/CHANGELOG-API.md).

Status: **Milestone 0 (fondasi)**: autentikasi, peran, format error, audit log, health check, dan OpenAPI.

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
4. Jalankan migrasi dan seeder (membuat tiga peran dan akun admin), lalu server:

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

Test memakai MySQL, bukan SQLite, karena test konkurensi pada milestone berikutnya butuh penguncian baris (`lockForUpdate`).

CI (GitHub Actions, `.github/workflows/ci.yml`) menjalankan keempatnya. CI gagal bila `openapi.json` yang di-commit tidak sama dengan hasil ekspor dari kode.

## Autentikasi (SPA)

Frontend dan API berjalan di domain yang sama, dan autentikasi memakai cookie sesi.

1. `GET /sanctum/csrf-cookie` menyetel cookie `XSRF-TOKEN`.
2. `POST /api/v1/auth/login` dengan `{ "username", "password" }` dan header `X-XSRF-TOKEN` (nilai cookie tadi). Anggota memakai nomor anggota sebagai username.
3. Permintaan berikutnya cukup mengirim cookie (`credentials: 'include'`), ditambah header `X-XSRF-TOKEN` untuk metode yang mengubah data.
4. `GET /api/v1/me` mengembalikan profil dan peran. `POST /api/v1/auth/logout` mengakhiri sesi.

Saat pengembangan dengan dev server frontend di port lain, daftarkan host-nya di `SANCTUM_STATEFUL_DOMAINS` dan origin-nya di `CORS_ALLOWED_ORIGINS`.

## Format error

Semua error API berbentuk:

```json
{ "message": "Pesan untuk pengguna", "code": "KODE_STABIL", "errors": { "field": ["..."] } }
```

`errors` hanya muncul pada error validasi. Daftar kode ada di `app/Enums/ErrorCode.php` dan di skema `ApiError` pada `openapi.json`.
