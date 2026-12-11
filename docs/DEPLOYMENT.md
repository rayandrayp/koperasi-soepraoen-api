# Panduan deployment

Target: satu VPS Ubuntu 24.04 dengan Nginx, PHP-FPM 8.3, dan MySQL 8.4.

- Nginx menyajikan frontend statis di `/` dan meneruskan `/api` ke Laravel.
- Frontend dan API berada di satu domain, sehingga cookie sesi Sanctum dan CSRF berjalan tanpa CORS.

Contoh di bawah memakai domain `koperasi.example` dan direktori `/var/www/koperasi`. Ganti sesuai server.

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

Di production, API **menolak melayani permintaan** (error 500, tercatat di log) bila `APP_DEBUG=true`, `APP_KEY` kosong, `PAYMENT_GATEWAY=fake`, atau `APP_URL` bukan `https://`.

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
- `php artisan schedule:list` menampilkan tiga tugas di atas.
- Login admin, ganti password, lalu kosongkan `ADMIN_PASSWORD` di `.env` dan jalankan `php artisan config:cache`.
