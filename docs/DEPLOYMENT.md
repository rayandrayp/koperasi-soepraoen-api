# Panduan deployment

Target: server RS dengan Ubuntu dan Apache 2.4 yang dipakai bersama aplikasi lain, PHP-FPM 8.3, dan MySQL 8.4.

- Apache menyajikan frontend statis di `/` dan meneruskan `/api` ke Laravel.
- Frontend dan API berada di satu domain, sehingga cookie sesi Sanctum dan CSRF berjalan tanpa CORS.

```
/var/www/
├── koperasi/          frontend (hasil build)
├── koperasi-api/      API produksi, database koperasi
├── koperasi-api-dev/  API sandbox, database koperasi_dev (§12)
└── ...                aplikasi RS lain
```

Contoh di bawah memakai domain `koperasi.example`. Ganti sesuai server. Perintah ditulis `php8.3`, bukan `php`, karena `php` di server bersama bisa versi lain.

## 1. Paket server

```bash
sudo apt update
sudo apt install supervisor unzip git \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-intl php8.3-bcmath \
  php8.3-xml php8.3-curl php8.3-zip php8.3-gd
# Composer: https://getcomposer.org/download/
```

- Ubuntu 24.04 menyediakan PHP 8.3. Versi Ubuntu lain membutuhkan repo tambahan (mis. `ppa:ondrej/php`); pastikan dulu ke pengelola server.
- Memasang PHP 8.3 bisa mengubah perintah `php` bawaan yang dipakai cron aplikasi lain. Catat `php -v` sebelum memasang. Bila berubah sesudahnya, kembalikan dengan `sudo update-alternatives --set php /usr/bin/php<versi-lama>`.
- Apache dan MySQL biasanya sudah ada; jangan dipasang ulang. Periksa versinya dengan `apache2 -v` dan `mysql --version`. Aplikasi ini diuji di MySQL 8.4 dan 9.1. Bila server memakai versi lain atau MariaDB, uji di instans dev lebih dulu.
- Backup dan verifikasi restore membutuhkan `mysqldump` dan `mysql`.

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
sudo mkdir -p /var/www/koperasi /var/www/koperasi-api && sudo chown deploy:www-data /var/www/koperasi /var/www/koperasi-api
git clone <repo> /var/www/koperasi-api && cd /var/www/koperasi-api
php8.3 "$(command -v composer)" install --no-dev --optimize-autoloader
cp .env.example .env && chmod 600 .env && php8.3 artisan key:generate
# isi .env (lihat daftar periksa di bawah)
php8.3 artisan migrate --force
php8.3 artisan db:seed --force            # peran + admin pertama (ADMIN_PASSWORD)
php8.3 artisan storage:link
php8.3 artisan config:cache && php8.3 artisan route:cache && php8.3 artisan event:cache
chmod 700 bootstrap/cache storage/logs storage/app/private
sudo install -d -o deploy -g deploy -m 700 /var/backups/koperasi   # BACKUP_PATH
```

Jalankan sebagai user `deploy`, user yang sama dengan pool PHP-FPM (§5.1), cron, dan queue. `config:cache` menyalin isi `.env` ke `bootstrap/cache`, dan backup berisi seluruh database, jadi folder itu juga ditutup dari `www-data`. Berkas hasil build frontend disalin ke `/var/www/koperasi`.

Untuk pembaruan berikutnya pakai `scripts/deploy.sh` (§12.3).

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
| `APP_KEY` | hasil `php8.3 artisan key:generate` |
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
| `LOGIN_FAILURES_PER_IP` | bawaan 60 per 10 menit; naikkan sementara saat password dibagikan bila banyak anggota tertahan |
| `BRIDGING_ENVIRONMENT` | `production` |
| `SANCTUM_TOKEN_PREFIX` | `rstprod_` |
| `SCRAMBLE_DOCS_ENABLED` | `false` |
| `BRIDGING_ENABLED` | `false` sampai integrasi PUSKOPAD siap dipakai |
| `BRIDGING_RATE_PER_MINUTE`, `BRIDGING_LOG_KEEP_DAYS`, `BRIDGING_TOKEN_TTL_DAYS` | bawaan 60, 365, 365 |

Di dashboard Midtrans, atur URL notifikasi ke `https://koperasi.example/api/v1/webhooks/midtrans`.

## 5. Apache

Dua virtual host: produksi (frontend dan API satu domain) di bawah ini, dan dev di §12.2. Kedua konfigurasi sudah diuji di Apache 2.4 lokal dengan `scripts/bridging-smoke.sh`, tetapi tanpa SSL dan dengan PHP lewat TCP, bukan soket. Pasang dev lebih dulu di server.

```bash
sudo a2enmod proxy_fcgi setenvif rewrite ssl headers
```

Jangan menjalankan `a2enconf php8.3-fpm`, karena itu mengganti versi PHP semua situs di server.

### 5.1 Pool PHP-FPM

`/etc/php/8.3/fpm/pool.d/koperasi.conf`:

```ini
[koperasi]
user = deploy
group = www-data
listen = /run/php/koperasi.sock
listen.owner = www-data
listen.group = www-data
pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 2
pm.max_spare_servers = 4
```

Pool sendiri memisahkan aplikasi ini dari aplikasi lain yang memakai pool bawaan `www`. Karena berjalan sebagai `deploy`, `.env`, cache konfigurasi, log, dan backup bisa ditutup dari user `www-data` yang dipakai aplikasi lain (§3). Sesuaikan `pm.max_children` dengan memori server.

```bash
sudo php-fpm8.3 -t && sudo systemctl reload php8.3-fpm
```

### 5.2 Tutup folder API dari situs lain

Wajib di server bersama. Situs yang membuka `/var/www` langsung bisa menampilkan `http://<server>/koperasi-api/.env`. `/etc/apache2/conf-available/koperasi-tutup.conf`:

```apache
<Directory /var/www/koperasi-api>
    Require all denied
</Directory>
<Directory /var/www/koperasi-api-dev>
    Require all denied
</Directory>
```

```bash
sudo a2enconf koperasi-tutup
```

Hanya `public/` yang dibuka kembali, dan hanya di virtual host masing-masing.

### 5.3 Virtual host produksi

`/etc/apache2/sites-available/koperasi.conf`:

```apache
<VirtualHost *:80>
    ServerName koperasi.example
    Redirect permanent / https://koperasi.example/
</VirtualHost>

<VirtualHost *:443>
    ServerName koperasi.example

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/koperasi.example/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/koperasi.example/privkey.pem

    # Unggah foto produk dan CSV: 10 MB
    LimitRequestBody 10485760

    # Frontend statis (hasil build SPA)
    DocumentRoot /var/www/koperasi
    <Directory /var/www/koperasi>
        AllowOverride None
        Options FollowSymLinks
        Require all granted
        FallbackResource /index.html
    </Directory>

    # API Laravel dan foto produk
    Alias /index.php /var/www/koperasi-api/public/index.php
    Alias /storage /var/www/koperasi-api/public/storage
    RewriteEngine On
    RewriteRule ^/(api|sanctum)(/|$) /index.php [PT,L]
    <Directory /var/www/koperasi-api/public>
        AllowOverride None
        Options FollowSymLinks
        CGIPassAuth On
        Require all granted
    </Directory>

    <LocationMatch "/\.(?!well-known/)">
        Require all denied
    </LocationMatch>

    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/koperasi.sock|fcgi://localhost"
    </FilesMatch>

    ErrorLog ${APACHE_LOG_DIR}/koperasi-error.log
    CustomLog ${APACHE_LOG_DIR}/koperasi-access.log combined
</VirtualHost>
```

`CGIPassAuth On` meneruskan header `Authorization` ke PHP. Tanpa itu, token API bridging tidak terbaca dan semua panggilan dijawab 401.

Aktifkan setelah sertifikat ada (§6):

```bash
sudo a2ensite koperasi
sudo apache2ctl configtest && sudo systemctl reload apache2
```

Pakai `reload`, bukan `restart`, agar aplikasi lain di server tidak terputus.

### 5.4 Bila ada proxy di depan Apache

Bila akses dari internet melewati proxy atau load balancer, atur `trustProxies` di `bootstrap/app.php` agar `X-Forwarded-Proto` dan IP klien terbaca benar. IP klien dipakai oleh rate limit (termasuk batas login gagal: tanpa pengaturan ini, 60 login gagal dari siapa pun menahan login semua orang) dan oleh pembatasan IP API bridging. Pengaturan ini belum ada di kode; tambahkan setelah alamat proxy diketahui, dan jangan mempercayai semua alamat.

## 6. SSL

Bila server sudah punya sertifikat yang mencakup domain ini (misalnya wildcard), pakai jalurnya di virtual host dan lewati langkah ini.

```bash
sudo apt install certbot python3-certbot-apache
sudo certbot certonly --apache -d koperasi.example
```

Certbot membutuhkan domain yang sudah mengarah ke server dan port 80 yang terbuka dari internet. Perpanjangan berjalan otomatis; periksa dengan `sudo certbot renew --dry-run`. Agar Apache memuat sertifikat baru, tambahkan `--deploy-hook "systemctl reload apache2"` pada perintah `certonly`.

## 7. Scheduler (cron)

Satu baris cron untuk user aplikasi (`crontab -e -u deploy`):

```cron
* * * * * cd /var/www/koperasi-api && php8.3 artisan schedule:run >> /dev/null 2>&1
```

Tugas terjadwal (lihat `php8.3 artisan schedule:list`):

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
command=php8.3 /var/www/koperasi-api/artisan queue:work --sleep=3 --tries=3 --max-time=3600
user=deploy
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/www/koperasi-api/storage/logs/queue.log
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
php8.3 artisan backup:database                 # buat backup sekarang
php8.3 artisan backup:verify                   # uji restore backup terbaru
php8.3 artisan backup:verify /path/file.sql.gz # uji restore berkas tertentu
```

`backup:verify` memulihkan backup ke database `BACKUP_VERIFY_DATABASE`, lalu memeriksa:

- tabel inti ada;
- stok produk sama dengan jumlah mutasi stok;
- saldo dompet sama dengan jumlah mutasi saldo;
- jumlah migrasi tidak kurang dari aplikasi.

Database sementara itu lalu dihapus. Kode keluar ≠ 0 berarti ada masalah; rinciannya ada di log.

**Salinan di luar server (wajib diatur sendiri).** Backup yang hanya ada di server yang sama ikut hilang bila server rusak. Contoh dengan rclone ke penyimpanan objek, dijalankan setelah backup:

```cron
30 1 * * * rclone copy /var/backups/koperasi remote:koperasi-backup --max-age 48h
```

### Restore ke production

Lakukan hanya bila perlu memulihkan data. Semua transaksi sesudah waktu backup akan hilang.

```bash
php8.3 artisan down
mysqldump --single-transaction koperasi | gzip > /var/backups/koperasi/sebelum-restore.sql.gz   # simpan kondisi saat ini
gunzip -c /var/backups/koperasi/koperasi-YYYYMMDD-HHMMSS.sql.gz | mysql -u koperasi -p koperasi
php8.3 artisan migrate --force   # bila backup berasal dari versi aplikasi yang lebih lama
php8.3 artisan wallet:check      # cocokkan saldo dengan ledger
php8.3 artisan stock:check       # cocokkan stok dengan ledger
php8.3 artisan savings-loan:check  # cocokkan simpanan dan pembayaran pinjaman dengan ledger
php8.3 artisan up
```

## 10. Data contoh (staging saja)

```bash
php8.3 artisan db:seed --class=DemoSeeder
```

Seeder ini membuat 12 produk, kasir `kasir.demo`, dan 10 anggota bersaldo, dengan password `DEMO_PASSWORD`. Seeder menolak berjalan di production.

## 11. Pemeriksaan setelah deploy

- `curl https://koperasi.example/api/v1/health` mengembalikan `status: ok`. Nilai `backup` menjadi `ok` setelah backup pertama.
- `curl -I http://<server>/koperasi-api/.env` lewat situs lain di server mengembalikan 403 atau 404, begitu pula `koperasi-api-dev`.
- Aplikasi lain di server masih berjalan, dan `php -v` tetap versi semula.
- Header respons memuat `Strict-Transport-Security` dan `X-Request-Id`.
- `php8.3 artisan schedule:list` menampilkan tugas-tugas di atas.
- Login admin, ganti password, lalu kosongkan `ADMIN_PASSWORD` di `.env` dan jalankan `php8.3 artisan config:cache`.

## 12. Dua lingkungan: dev dan prod

Untuk integrasi PUSKOPAD (`docs/RENCANA-BRIDGING.md`) server menjalankan dua instans aplikasi yang terpisah penuh:

| | **Dev / sandbox** | **Prod** |
|---|---|---|
| Untuk | Uji coba tim PUSKOPAD dan uji rilis sebelum prod | Data koperasi |
| Domain | `dev.koperasi.example` | `koperasi.example` |
| Direktori API | `/var/www/koperasi-api-dev` | `/var/www/koperasi-api` |
| Frontend | tidak ada (PUSKOPAD hanya memanggil API) | `/var/www/koperasi` |
| Kode | cabang `main` | tag rilis `vX.Y.Z` |
| Database / user DB | `koperasi_dev` / `koperasi_dev` | `koperasi` / `koperasi` |
| Data | **Sintetis saja** (`DemoSeeder`); tidak pernah diisi dari backup prod | Data koperasi |
| PHP-FPM | pool `koperasi-dev`, soket `/run/php/koperasi-dev.sock` | pool `koperasi`, soket `/run/php/koperasi.sock` |
| Queue (supervisor) | `koperasi-dev-queue` | `koperasi-queue` |
| Backup | retensi 3 hari, tanpa salinan luar server | retensi 14 hari + salinan luar server |

Keduanya di server RS yang sama, sebagai clone git terpisah, bukan salinan atau symlink, karena versinya bisa berbeda. Bila beban dev mengganggu prod, dev dipindah ke server lain dengan langkah yang sama.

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
| `SCRAMBLE_DOCS_ENABLED` | `true` (hanya membuka `/docs/bridging`) | `false` |
| `ADMIN_PASSWORD` | password khusus dev, **tetap diisi**: dipakai setiap reset sandbox | kosongkan setelah seeding pertama |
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
sudo mkdir -p /var/www/koperasi-api-dev && sudo chown deploy:www-data /var/www/koperasi-api-dev
git clone <repo> /var/www/koperasi-api-dev && cd /var/www/koperasi-api-dev
php8.3 "$(command -v composer)" install --no-dev --optimize-autoloader
cp .env.example .env && chmod 600 .env && php8.3 artisan key:generate   # isi .env sesuai kolom Dev di §12.1
php8.3 artisan migrate --force
php8.3 artisan db:seed --force && php8.3 artisan db:seed --class=BridgingSandboxSeeder --force   # data demo + 40 anggota sintetis
php8.3 artisan storage:link && php8.3 artisan optimize
chmod 700 bootstrap/cache storage/logs storage/app/private
sudo install -d -o deploy -g deploy -m 700 /var/backups/koperasi-dev
```

User DB dev tidak diberi hak apa pun pada database `koperasi` atau database aplikasi lain, dan sebaliknya. `bridging:sandbox-reset` menghapus seluruh isi database yang ditunjuk `.env` dev, jadi hak yang sempit mencegah salah hapus bila `.env` keliru.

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

**Virtual host dev** `/etc/apache2/sites-available/koperasi-dev.conf`:

```apache
<VirtualHost *:80>
    ServerName dev.koperasi.example
    Redirect permanent / https://dev.koperasi.example/
</VirtualHost>

<VirtualHost *:443>
    ServerName dev.koperasi.example

    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/dev.koperasi.example/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/dev.koperasi.example/privkey.pem

    LimitRequestBody 10485760

    DocumentRoot /var/www/koperasi-api-dev/public
    <Directory /var/www/koperasi-api-dev/public>
        AllowOverride All
        Options FollowSymLinks
        CGIPassAuth On
        Require all granted
    </Directory>

    <FilesMatch "\.php$">
        SetHandler "proxy:unix:/run/php/koperasi-dev.sock|fcgi://localhost"
    </FilesMatch>

    # Agar dev tidak terindeks mesin pencari
    Header always set X-Robots-Tag "noindex, nofollow"

    ErrorLog ${APACHE_LOG_DIR}/koperasi-dev-error.log
    CustomLog ${APACHE_LOG_DIR}/koperasi-dev-access.log combined
</VirtualHost>
```

Modul Apache dan `koperasi-tutup` di §5 harus sudah aktif.

```bash
sudo certbot certonly --apache -d dev.koperasi.example
sudo php-fpm8.3 -t && sudo systemctl reload php8.3-fpm
sudo a2ensite koperasi-dev
sudo apache2ctl configtest && sudo systemctl reload apache2
```

**Cron dev** (baris kedua di `crontab -e -u deploy`):

```cron
* * * * * cd /var/www/koperasi-api-dev && php8.3 artisan schedule:run >> /dev/null 2>&1
```

**Supervisor dev** `/etc/supervisor/conf.d/koperasi-dev-queue.conf`: salin §8 dengan nama program `koperasi-dev-queue` dan path `/var/www/koperasi-api-dev`.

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

Lokasi, URL, nama queue, dan perintah PHP (`DEPLOY_PHP`, bawaan `php8.3`) bisa diubah lewat `DEPLOY_DIR_DEV`/`DEPLOY_DIR_PROD`, `DEPLOY_URL_DEV`/`DEPLOY_URL_PROD`, dan `DEPLOY_QUEUE_DEV`/`DEPLOY_QUEUE_PROD`. Deploy otomatis dari GitHub Actions belum dipakai (RENCANA-BRIDGING K7).

### 12.4 Klien dan token API bridging

API bridging (`/api/bridging/v1`) mati selama `BRIDGING_ENABLED=false`. Langkah menyalakannya untuk PUSKOPAD, di instans dev lebih dulu:

```bash
php8.3 artisan bridging:client-create "PUSKOPAD Sandbox" --ip=203.0.113.10 --note="Kontak teknis: ..."
php8.3 artisan bridging:token-issue "PUSKOPAD Sandbox" --name=sinkron --scope=members --scope=savings --scope=loans --scope=deductions --scope=store --days=365
# di prod beri hanya cakupan yang disepakati dengan PUSKOPAD
# teks token tampil sekali; serahkan lewat saluran aman, bukan chat atau email biasa
# lalu isi BRIDGING_ENABLED=true di .env dan jalankan: php8.3 artisan config:cache
curl -H "Authorization: Bearer <token>" https://dev.koperasi.example/api/bridging/v1/ping
```

- Klien dan token juga bisa dikelola admin lewat `/api/v1/integration-clients`. Log akses ada di `/api/v1/integration-access-logs`.
- Mencabut token: `php8.3 artisan bridging:token-revoke "PUSKOPAD Sandbox" <id-token>`. Mencabut semua akses klien: ubah statusnya menjadi `revoked` lewat API admin.
- Saat insiden: isi `BRIDGING_ENABLED=false` lalu `php8.3 artisan config:cache`. Semua rute bridging langsung menjawab 503 (429 bila satu IP terus memanggil) tanpa perlu deploy.
- Di prod, `--ip` harus berisi IP server PUSKOPAD. `0.0.0.0/0` ditolak.
- Bila Apache berada di belakang proxy, atur `trustProxies` lebih dulu (§5.4) agar IP yang diperiksa adalah IP PUSKOPAD, bukan IP proxy. Tanpa itu, panggilan salah dari siapa pun juga ikut menahan PUSKOPAD, karena batas panggilan ditolak dihitung per IP.

### 12.5 Sandbox PUSKOPAD (instans dev)

Isi `BRIDGING_ENABLED=true` di `.env` dev, lalu reset sandbox:

```bash
cd /var/www/koperasi-api-dev
php8.3 artisan bridging:sandbox-reset          # minta konfirmasi; --force untuk tanpa tanya
scripts/bridging-smoke.sh https://dev.koperasi.example/api/bridging/v1 '<token yang tampil>'
```

- Reset **menghapus seluruh database dev**, termasuk akun staf dev. Command menolak berjalan bila `APP_ENV=production` atau `BRIDGING_ENVIRONMENT` bukan `sandbox`.
- `ADMIN_PASSWORD` di `.env` dev harus terisi. Bila kosong, command menolak sebelum menghapus apa pun.
- **Reset di awal bulan** selama PUSKOPAD masih menguji. Daftar potongan yang sudah diposting hanya dibuat untuk satu bulan sebelum reset, sehingga tanpa reset smoke test gagal setelah bulan berganti. Kabari PUSKOPAD lebih dulu.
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
- [ ] `BRIDGING_ENABLED=true` di `.env` prod, lalu `php8.3 artisan config:cache`.
- [ ] Prosedur insiden dipahami admin: matikan `BRIDGING_ENABLED`, cabut token, periksa `/api/v1/integration-access-logs`.
