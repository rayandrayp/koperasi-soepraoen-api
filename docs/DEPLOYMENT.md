# Panduan deployment

Target: satu VPS Ubuntu 24.04 dengan Nginx, PHP-FPM 8.3, dan MySQL 8.4.

- Nginx menyajikan frontend statis di `/` dan meneruskan `/api` ke Laravel.
- Frontend dan API berada di satu domain, sehingga cookie sesi Sanctum dan CSRF berjalan tanpa CORS.

Contoh di bawah memakai domain `koperasi.example` dan direktori `/var/www/koperasi`. Ganti sesuai server. Instans dev untuk integrasi PUSKOPAD dijelaskan di §12.

## 1. Paket server

```bash
sudo apt update
sudo apt install nginx mysql-server mysql-client supervisor unzip git \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-intl php8.3-bcmath \
  php8.3-xml php8.3-curl php8.3-zip php8.3-gd
# Composer: https://getcomposer.org/download/
```

`mysql-client` menyediakan `mysqldump` dan `mysql`, yang dipakai backup dan verifikasi restore.

## 2. Database

```sql
CREATE DATABASE koperasi CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'koperasi'@'localhost' IDENTIFIED BY '<password-kuat>';
GRANT ALL PRIVILEGES ON koperasi.* TO 'koperasi'@'localhost';
-- Untuk backup:verify (database sementara, dibuat dan dihapus otomatis):
GRANT ALL PRIVILEGES ON koperasi_restore_check.* TO 'koperasi'@'localhost';
```

## 3. Kode aplikasi

```bash
sudo mkdir -p /var/www/koperasi && sudo chown deploy:www-data /var/www/koperasi
cd /var/www/koperasi
git clone <repo> api && cd api
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate
# isi .env (lihat daftar periksa di bawah)
php artisan migrate --force
php artisan db:seed --force            # peran + admin pertama (ADMIN_PASSWORD)
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan event:cache
sudo chown -R deploy:www-data storage bootstrap/cache && sudo chmod -R ug+rwX storage bootstrap/cache
```

Untuk pembaruan berikutnya:

```bash
php artisan down
git pull && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
php artisan up
sudo supervisorctl restart koperasi-queue:*
```

## 4. Daftar periksa `.env` production

Di production, API **menolak melayani permintaan** (error 500, tercatat di log) bila:
- `APP_DEBUG=true`;
- `APP_KEY` kosong;
- `PAYMENT_GATEWAY=fake`;
- `APP_URL` bukan `https://`;
- `BRIDGING_ENVIRONMENT` bukan `production` (juga bila tidak diisi);
- `SANCTUM_TOKEN_PREFIX` berawalan `rstdev_`;
- `SCRAMBLE_DOCS_ENABLED=true`.

| Variabel | Nilai |
|---|---|
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://koperasi.example` |
| `APP_KEY` | hasil `php artisan key:generate` |
| `LOG_STACK` | `json`, log JSON harian di `storage/logs/laravel-*.json`, 14 hari |
| `LOG_LEVEL` | `info` |
| `DB_*` | user khusus aplikasi, bukan `root` |
| `SESSION_DRIVER` | `database` (agar sesi anggota nonaktif bisa dicabut) |
| `SESSION_DOMAIN` | `koperasi.example` |
| `SESSION_SECURE_COOKIE` | `true` |
| `SANCTUM_STATEFUL_DOMAINS` | `koperasi.example` |
| `CORS_ALLOWED_ORIGINS` | kosong pada deployment satu domain |
| `PAYMENT_GATEWAY` | `midtrans` |
| `MIDTRANS_SERVER_KEY` | server key produksi |
| `MIDTRANS_IS_PRODUCTION` | `true` |
| `ADMIN_PASSWORD` | hanya untuk seeding pertama; kosongkan sesudahnya |
| `STORE_*` | identitas toko di struk |
| `BACKUP_PATH` | mis. `/var/backups/koperasi` (di luar direktori aplikasi) |
| `BACKUP_KEEP_DAYS` | `14` |
| `BRIDGING_ENVIRONMENT` | `production` |
| `SANCTUM_TOKEN_PREFIX` | `rstprod_` |
| `SCRAMBLE_DOCS_ENABLED` | `false` |
| `BRIDGING_ENABLED` | `false` sampai integrasi PUSKOPAD siap dipakai |
| `BRIDGING_RATE_PER_MINUTE`, `BRIDGING_LOG_KEEP_DAYS`, `BRIDGING_TOKEN_TTL_DAYS` | bawaan 60, 365, 365 |

Di dashboard Midtrans, atur URL notifikasi ke `https://koperasi.example/api/v1/webhooks/midtrans`.

## 5. Nginx

```nginx
server {
    listen 80;
    server_name koperasi.example;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name koperasi.example;

    ssl_certificate     /etc/letsencrypt/live/koperasi.example/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/koperasi.example/privkey.pem;

    client_max_body_size 10m;   # unggah foto produk dan CSV

    # Frontend statis (hasil build SPA)
    root /var/www/koperasi/web;
    index index.html;

    location / {
        try_files $uri $uri/ /index.html;
    }

    # API Laravel
    location ^~ /api/ {
        root /var/www/koperasi/api/public;
        try_files $uri /index.php?$query_string;
    }

    location ^~ /sanctum/ {
        root /var/www/koperasi/api/public;
        try_files $uri /index.php?$query_string;
    }

    location ^~ /storage/ {
        root /var/www/koperasi/api/public;   # foto produk
    }

    location = /index.php {
        root /var/www/koperasi/api/public;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        include fastcgi_params;
        fastcgi_param HTTPS on;
    }

    location ~ /\. { deny all; }
}
```

Bila Nginx berada di belakang proxy atau load balancer lain, atur `trustProxies` agar `X-Forwarded-Proto` dan IP klien terbaca benar. IP klien dipakai oleh rate limit.

## 6. SSL

```bash
sudo apt install certbot python3-certbot-nginx
sudo certbot --nginx -d koperasi.example
```

Certbot memasang timer perpanjangan otomatis. Periksa dengan `sudo certbot renew --dry-run`.

## 7. Scheduler (cron)

Satu baris cron untuk user aplikasi (`crontab -e -u deploy`):

```cron
* * * * * cd /var/www/koperasi/api && php artisan schedule:run >> /dev/null 2>&1
```

Tugas terjadwal (lihat `php artisan schedule:list`):

| Tugas | Jadwal (WIB) |
|---|---|
| `orders:expire`: merapikan pesanan dan QRIS kedaluwarsa | setiap menit |
| `backup:database`: backup harian dan penghapusan backup lama | 01.00 |
| `backup:verify`: uji restore ke database sementara | Minggu 02.00 |
| `bridging:prune-logs`: menghapus log akses API bridging yang melewati `BRIDGING_LOG_KEEP_DAYS` | 03.00 |

## 8. Queue worker (supervisor)

`/etc/supervisor/conf.d/koperasi-queue.conf`:

```ini
[program:koperasi-queue]
command=php /var/www/koperasi/api/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=deploy
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/www/koperasi/api/storage/logs/queue.log
```

```bash
sudo supervisorctl reread && sudo supervisorctl update
```

## 9. Backup dan restore

Backup harian berupa `BACKUP_PATH/koperasi-YYYYMMDD-HHMMSS.sql.gz` (waktu UTC).

- Dibuat dengan `mysqldump --single-transaction`, sehingga konsisten tanpa mengunci tabel.
- Disimpan `BACKUP_KEEP_DAYS` hari; backup terbaru tidak pernah dihapus.
- `GET /api/v1/health` menampilkan `backup: ok | stale | missing`. Pasang pemantau uptime yang memberi peringatan bila nilainya bukan `ok`.

Perintah manual:

```bash
php artisan backup:database                 # buat backup sekarang
php artisan backup:verify                   # uji restore backup terbaru
php artisan backup:verify /path/file.sql.gz # uji restore berkas tertentu
```

`backup:verify` memulihkan backup ke database `BACKUP_VERIFY_DATABASE`, lalu memeriksa:

- tabel inti ada;
- stok produk sama dengan jumlah mutasi stok;
- saldo dompet sama dengan jumlah mutasi saldo;
- jumlah migrasi tidak kurang dari aplikasi.

Database sementara itu lalu dihapus. Kode keluar ≠ 0 berarti ada masalah; rinciannya ada di log.

**Salinan di luar server (wajib diatur sendiri).** Backup yang hanya ada di VPS yang sama ikut hilang bila server rusak. Contoh dengan rclone ke penyimpanan objek, dijalankan setelah backup:

```cron
30 1 * * * rclone copy /var/backups/koperasi remote:koperasi-backup --max-age 48h
```

### Restore ke production

Lakukan hanya bila perlu memulihkan data. Semua transaksi sesudah waktu backup akan hilang.

```bash
php artisan down
mysqldump --single-transaction koperasi | gzip > /var/backups/koperasi/sebelum-restore.sql.gz   # simpan kondisi saat ini
gunzip -c /var/backups/koperasi/koperasi-YYYYMMDD-HHMMSS.sql.gz | mysql -u koperasi -p koperasi
php artisan migrate --force   # bila backup berasal dari versi aplikasi yang lebih lama
php artisan wallet:check      # cocokkan saldo dengan ledger
php artisan stock:check       # cocokkan stok dengan ledger
php artisan savings-loan:check  # cocokkan simpanan dan pembayaran pinjaman dengan ledger
php artisan up
```

## 10. Data contoh (staging saja)

```bash
php artisan db:seed --class=DemoSeeder
```

Seeder ini membuat 12 produk, kasir `kasir.demo`, dan 10 anggota bersaldo, dengan password `DEMO_PASSWORD`. Seeder menolak berjalan di production.

## 11. Pemeriksaan setelah deploy

- `curl https://koperasi.example/api/v1/health` mengembalikan `status: ok`. Nilai `backup` menjadi `ok` setelah backup pertama.
- Header respons memuat `Strict-Transport-Security` dan `X-Request-Id`.
- `php artisan schedule:list` menampilkan tugas-tugas di atas.
- Login admin, ganti password, lalu kosongkan `ADMIN_PASSWORD` di `.env` dan jalankan `php artisan config:cache`.

## 12. Dua lingkungan: dev dan prod

Untuk integrasi PUSKOPAD (`docs/RENCANA-BRIDGING.md`) server menjalankan dua instans aplikasi yang terpisah penuh:

| | **Dev / sandbox** | **Prod** |
|---|---|---|
| Untuk | Uji coba tim PUSKOPAD dan uji rilis sebelum prod | Data koperasi |
| Domain | `dev.koperasi.example` | `koperasi.example` |
| Direktori | `/var/www/koperasi-dev/{api,web}` | `/var/www/koperasi/{api,web}` |
| Kode | cabang `main` | tag rilis `vX.Y.Z` |
| Database / user DB | `koperasi_dev` / `koperasi_dev` | `koperasi` / `koperasi` |
| Data | **Sintetis saja** (`DemoSeeder`); tidak pernah diisi dari backup prod | Data koperasi |
| PHP-FPM | pool `koperasi-dev`, soket `/run/php/koperasi-dev.sock` | pool bawaan `www`, soket `/run/php/php8.3-fpm.sock` |
| Queue (supervisor) | `koperasi-dev-queue` | `koperasi-queue` |
| Backup | retensi 3 hari, tanpa salinan luar server | retensi 14 hari + salinan luar server |

Usulan bawaan: satu VPS, subdomain `dev.`. Bila beban dev mengganggu prod, dev dipindah ke VPS kecil tersendiri dengan langkah yang sama.

### 12.1 `.env` per lingkungan

| Variabel | Dev | Prod |
|---|---|---|
| `APP_ENV` | `staging` | `production` |
| `APP_DEBUG` | `false` | `false` |
| `APP_URL` | `https://dev.koperasi.example` | `https://koperasi.example` |
| `APP_KEY` | dibuat sendiri (`key:generate`) | dibuat sendiri, **berbeda** dari dev |
| `DB_DATABASE` / `DB_USERNAME` | `koperasi_dev` / `koperasi_dev` | `koperasi` / `koperasi` |
| `SESSION_DOMAIN`, `SANCTUM_STATEFUL_DOMAINS` | `dev.koperasi.example` | `koperasi.example` |
| `BRIDGING_ENVIRONMENT` | `sandbox` | `production` |
| `BRIDGING_ENABLED` | `true` | `false` sampai checklist §12.6 selesai |
| `SANCTUM_TOKEN_PREFIX` | `rstdev_` | `rstprod_` |
| `SCRAMBLE_DOCS_ENABLED` | `true` (`/docs/api`) | `false` |
| `PAYMENT_GATEWAY` | `fake` atau Midtrans sandbox (`MIDTRANS_IS_PRODUCTION=false`) | `midtrans`, kunci produksi |
| `BACKUP_PATH` / `BACKUP_KEEP_DAYS` | `/var/backups/koperasi-dev` / `3` | `/var/backups/koperasi` / `14` |
| `BACKUP_VERIFY_DATABASE` | `koperasi_dev_restore_check` | `koperasi_restore_check` |

Penjaga di prod (§4) menolak `BRIDGING_ENVIRONMENT` selain `production`, prefix token `rstdev_`, dan `SCRAMBLE_DOCS_ENABLED=true`. Kesalahan menyalin `.env` dev ke prod langsung terlihat sebagai error 500, bukan diam-diam melayani.

### 12.2 Memasang instans dev

Ikuti §2–§3 dengan nama dev:

```sql
CREATE DATABASE koperasi_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'koperasi_dev'@'localhost' IDENTIFIED BY '<password-lain>';
GRANT ALL PRIVILEGES ON koperasi_dev.* TO 'koperasi_dev'@'localhost';
GRANT ALL PRIVILEGES ON koperasi_dev_restore_check.* TO 'koperasi_dev'@'localhost';
```

```bash
sudo mkdir -p /var/www/koperasi-dev && sudo chown deploy:www-data /var/www/koperasi-dev
cd /var/www/koperasi-dev && git clone <repo> api && cd api
composer install --no-dev --optimize-autoloader
cp .env.example .env && php artisan key:generate   # isi .env sesuai kolom Dev di §12.1
php artisan migrate --force
php artisan db:seed --force && php artisan db:seed --class=BridgingSandboxSeeder --force   # data demo + 40 anggota sintetis
php artisan storage:link && php artisan optimize
```

User DB dev tidak diberi hak apa pun pada database `koperasi`, dan sebaliknya.

**Pool PHP-FPM dev** `/etc/php/8.3/fpm/pool.d/koperasi-dev.conf`:

```ini
[koperasi-dev]
user = deploy
group = www-data
listen = /run/php/koperasi-dev.sock
listen.owner = www-data
listen.group = www-data
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 60s
```

Pool terpisah membatasi dev ke 4 proses, sehingga uji beban PUSKOPAD di dev tidak menghabiskan PHP-FPM prod.

**Nginx dev:** salin server block §5 menjadi `/etc/nginx/sites-available/koperasi-dev`, lalu ganti:
- `server_name` dan path sertifikat menjadi `dev.koperasi.example`;
- semua `/var/www/koperasi/` menjadi `/var/www/koperasi-dev/`;
- `fastcgi_pass` menjadi `unix:/run/php/koperasi-dev.sock`.

Tambahkan juga `add_header X-Robots-Tag "noindex, nofollow" always;` agar dev tidak terindeks mesin pencari.

```bash
sudo certbot --nginx -d dev.koperasi.example
sudo systemctl reload php8.3-fpm nginx
```

**Cron dev** (baris kedua di `crontab -e -u deploy`):

```cron
* * * * * cd /var/www/koperasi-dev/api && php artisan schedule:run >> /dev/null 2>&1
```

**Supervisor dev** `/etc/supervisor/conf.d/koperasi-dev-queue.conf`: salin §8 dengan nama program `koperasi-dev-queue` dan path `/var/www/koperasi-dev/api`.

### 12.3 Alur rilis

```
cabang fitur ──PR──▶ main ──deploy──▶ DEV ──uji──▶ tag vX.Y.Z ──deploy──▶ PROD
```

1. PR ke `main`; CI memeriksa Pint, Larastan, Pest, dan `openapi.json`.
2. Setelah merge, deploy ke dev: `scripts/deploy.sh dev`.
3. Uji di dev: `curl https://dev.koperasi.example/api/v1/health`, login, alur yang berubah, `scripts/bridging-smoke.sh https://dev.koperasi.example/api/bridging/v1 <token-sandbox>`, dan uji dari pihak PUSKOPAD bila kontrak bridging berubah.
4. Buat tag rilis di `main` (`git tag v1.4.0 && git push origin v1.4.0`), lalu deploy ke prod: `scripts/deploy.sh prod v1.4.0`.

`scripts/deploy.sh` dijalankan di server sebagai user `deploy`. Urutannya:
- memeriksa bahwa `BRIDGING_ENVIRONMENT` di `.env` direktori itu cocok dengan target (`sandbox` untuk dev, `production` untuk prod), dan menolak bila tidak;
- `artisan down` → checkout (dev: cabang, maju cepat saja; prod: tag) → `composer install --no-dev` → `migrate --force` → `optimize` → `up`;
- restart queue, lalu `GET /api/v1/health` harus `ok`.

Bila satu langkah gagal setelah `down`, instans **dibiarkan dalam mode pemeliharaan** agar tidak melayani kode dan skema setengah jadi. Perbaiki penyebabnya lalu jalankan ulang skrip, atau kembalikan dengan rollback.

**Rollback prod:** `scripts/deploy.sh prod <tag-sebelumnya>`. Migrasi dibuat aditif: kolom atau tabel tidak dihapus dalam rilis yang sama dengan kode yang berhenti memakainya. Dengan begitu kode tag lama tetap berjalan di skema baru, dan rollback tidak perlu `migrate:rollback`.

Lokasi, URL, dan nama queue bisa diubah lewat `DEPLOY_DIR_DEV`/`DEPLOY_DIR_PROD`, `DEPLOY_URL_DEV`/`DEPLOY_URL_PROD`, dan `DEPLOY_QUEUE_DEV`/`DEPLOY_QUEUE_PROD`. Deploy otomatis dari GitHub Actions belum dipakai (RENCANA-BRIDGING K7).

### 12.4 Klien dan token API bridging

API bridging (`/api/bridging/v1`) mati selama `BRIDGING_ENABLED=false`. Langkah menyalakannya untuk PUSKOPAD, di instans dev lebih dulu:

```bash
php artisan bridging:client-create "PUSKOPAD Sandbox" --ip=203.0.113.10 --note="Kontak teknis: ..."
php artisan bridging:token-issue "PUSKOPAD Sandbox" --name=sinkron --scope=members --scope=savings --scope=loans --scope=deductions --scope=store --days=365
# di prod beri hanya cakupan yang disepakati dengan PUSKOPAD
# teks token tampil sekali; serahkan lewat saluran aman, bukan chat atau email biasa
# lalu isi BRIDGING_ENABLED=true di .env dan jalankan: php artisan config:cache
curl -H "Authorization: Bearer <token>" https://dev.koperasi.example/api/bridging/v1/ping
```

- Klien dan token juga bisa dikelola admin lewat `/api/v1/integration-clients`. Log akses ada di `/api/v1/integration-access-logs`.
- Mencabut token: `php artisan bridging:token-revoke "PUSKOPAD Sandbox" <id-token>`. Mencabut semua akses klien: ubah statusnya menjadi `revoked` lewat API admin.
- Saat insiden: isi `BRIDGING_ENABLED=false` lalu `php artisan config:cache`. Semua rute bridging langsung menjawab 503 tanpa perlu deploy.
- Di prod, `--ip` harus berisi IP server PUSKOPAD. `0.0.0.0/0` ditolak.
- Bila Nginx berada di belakang proxy lain, atur `trustProxies` agar IP yang diperiksa adalah IP PUSKOPAD, bukan IP proxy.

### 12.5 Sandbox PUSKOPAD (instans dev)

Isi `BRIDGING_ENABLED=true` di `.env` dev, lalu reset sandbox:

```bash
cd /var/www/koperasi-dev/api
php artisan bridging:sandbox-reset          # minta konfirmasi; --force untuk tanpa tanya
scripts/bridging-smoke.sh https://dev.koperasi.example/api/bridging/v1 '<token yang tampil>'
```

- Reset **menghapus seluruh database dev**, termasuk akun staf dev. Command menolak berjalan bila `APP_ENV=production` atau `BRIDGING_ENVIRONMENT` bukan `sandbox`.
- Setelah reset, token sandbox lama tidak berlaku. Kirim token baru ke PUSKOPAD lewat saluran aman.
- Kirim ke tim PUSKOPAD: base URL dev, token, `docs/KONTRAK-INTEGRASI-PUSKOPAD.md`, `docs/bridging-openapi.json`, dan `docs/contoh/klien-bridging.php`. Pertanyaan yang perlu mereka jawab lebih dulu: `docs/PERTANYAAN-PUSKOPAD.md`.
- Smoke test memanggil semua endpoint bridging dan keluar dengan kode 1 pada kegagalan pertama. Tokennya harus punya semua cakupan, seperti token dari `bridging:sandbox-reset`. Butuh `curl` dan `php`.

### 12.6 Checklist go-live prod (API bridging)

Disetujui pengurus sebelum token prod dibuat:

- [ ] Perjanjian kerja sama atau persetujuan tertulis pengurus untuk berbagi data anggota dengan PUSKOPAD.
- [ ] IP server PUSKOPAD (prod) diketahui dan didaftarkan lewat `bridging:client-create --ip=...`.
- [ ] PUSKOPAD lolos uji di dev untuk semua endpoint yang dipakai.
- [ ] Token prod dibuat dengan cakupan seperlunya dan diserahkan lewat saluran aman; penerimanya dicatat.
- [ ] Pemantau uptime memanggil `/api/bridging/v1/ping` dengan token pemantau tanpa cakupan (klien terpisah).
- [ ] `BRIDGING_ENABLED=true` di `.env` prod, lalu `php artisan config:cache`.
- [ ] Prosedur insiden dipahami admin: matikan `BRIDGING_ENABLED`, cabut token, periksa `/api/v1/integration-access-logs`.
