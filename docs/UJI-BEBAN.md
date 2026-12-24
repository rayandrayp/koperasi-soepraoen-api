# Uji beban backend

Dijalankan 2026-12-23 di komputer pengembangan, pada commit `a613a46` tanpa perubahan kode aplikasi.

> **Angka di sini bukan kapasitas produksi.** Server, MySQL, dan pembuat beban berjalan di satu komputer Windows. PHP dijalankan dengan `php-cgi`, bukan PHP-FPM di Linux. Yang dapat dipakai adalah kebenaran data, jenis error, dan urutan bagian yang lebih dulu jenuh. Kapasitas server RS harus diukur di sana, pada instance dev.

## Ringkasan

| Target | Hasil |
|---|---|
| Pelanggaran data nol | **Tercapai.** Stok, saldo, ledger, dan Idempotency-Key benar di semua putaran |
| p95 baca < 500 ms | Pemakaian wajar: tercapai sampai 1.200 pengguna (95 ms). Polling 2 detik: tercapai dengan 10 worker sampai 500 pengguna (210 ms), **gagal di 1.000** (5,3 detik) |
| p95 transaksi < 1.500 ms | Pemakaian wajar: tercapai (209 ms). Polling 1.000 pengguna dan lonjakan serentak D–F: **gagal** (3–7 detik) |
| 5xx < 0,1% | Tercapai di A–F. **Gagal di skenario tambahan G**: 9% (10 worker) dan 22% (24 worker) permintaan kode bayar serentak dijawab 500 |
| Login (dinilai terpisah) | 1.001 login dalam 60 detik tanpa error, p95 242 ms |

- **Titik melambat:** sekitar 250–290 permintaan/detik, tercapai di antara 500 dan 1.000 pengguna yang polling tiap 2 detik.
- **Penyebabnya CPU untuk PHP, bukan query.** `GET /me` memakan 20 ms, hanya 2–3 ms di antaranya untuk query.
- **Menambah worker dari 10 ke 24 tidak menolong.** Throughput naik paling banyak 8%, p95 memburuk, dan deadlock lebih sering.

## Lingkungan

| | |
|---|---|
| Komputer | Ryzen 7 5700G (8 inti, 16 thread), RAM 31,4 GB, Windows 11 |
| Pembagian CPU | server (Apache, PHP, MySQL) 12 thread, k6 4 thread |
| Server web | Apache 2.4.62 → `mod_proxy_fcgi` → `php-cgi` 8.3.14, OPcache aktif, cache route dan event aktif |
| Worker PHP | 10 (sama dengan `pm.max_children` di panduan deployment), lalu 24 sebagai pembanding |
| MySQL | 9.1.0, `koperasi_load` di 127.0.0.1:3317, `innodb_flush_log_at_trx_commit=1`, `sync_binlog=1`, selebihnya bawaan |
| Aplikasi | sesi, cache, dan antrean di database; `BCRYPT_ROUNDS=12`; `PAYMENT_GATEWAY=fake`; scheduler berjalan; rate limit aktif |
| Data | 1.200 anggota, 2 kasir, 502 produk, riwayat 90 hari: ±9.700 penjualan, ±1.500 pesanan, 200 pinjaman |
| Alat | k6 2.4.0 portabel, di luar proyek |

## Menjalankan ulang

Butuh WAMP (PHP 8.3, MySQL 9.1, Apache 2.4) dan k6. Lokasinya dapat diganti lewat parameter `uji.ps1`. Port 3317, 8140, dan 9140 harus kosong; MySQL untuk test juga memakai 3317, jadi jangan dijalankan bersamaan.

```powershell
scripts\load\uji.ps1 siapkan                      # sekali, ±5 menit
scripts\load\uji.ps1 jalan -Worker 10 -Singkat    # uji 5 pengguna
scripts\load\uji.ps1 jalan -Worker 10             # semua skenario, ±25 menit
scripts\load\uji.ps1 jalan -Worker 10 -Nama g -Hanya G
```

- Tiap putaran memulihkan database dari snapshot, jadi keadaan awalnya selalu sama.
- Hasil, log, dan data MySQL ada di `storage/app/private/uji-beban/` (tidak masuk git). Hapus folder itu untuk membersihkan semuanya.
- Skrip dan seeder berhenti bila `APP_ENV` bukan `load`, database bukan `koperasi_load` di 127.0.0.1:3317, atau gateway bukan `fake`.

## Skenario

| | Isi | Beban |
|---|---|---|
| A | Anggota membuka katalog, saldo, pesanan, simpanan, pinjaman, dengan jeda 3–10 detik; 2 kasir berjualan | 50–1.200 pengguna |
| B | 1.000 login dalam 60 detik | 16,7 login/detik |
| C | Polling tiap 2 detik: separuh kode bayar, separuh status pesanan | 50–1.200 pengguna |
| D | 300 anggota memesan 1 barang berstok 100 pada saat yang sama, 2 kasir menjual barang itu | sekali serentak |
| E | 20 anggota, masing-masing 5 checkout serentak, saldo cukup untuk satu | sekali serentak |
| F | 50 anggota dan 2 kasir mengirim Idempotency-Key yang sama 5 kali serentak | sekali serentak |
| G | 300 anggota membuat kode bayar pertama pada saat yang sama (tambahan, setelah deadlock ditemukan) | sekali serentak |

Tiap tahap A dan C: naik 30 detik, lalu diukur 60 detik. Tidak ada tahap yang berhenti karena 5xx > 5%.

**Penyesuaian terhadap daftar skenario, karena aturan aplikasi:**
- Kode bayar berlaku 60 detik, jadi anggota di C menerbitkan ulang dengan PIN. Pembuatan kode ikut terukur sebagai transaksi.
- Kira-kira 10% pengguna C memantau pesanan QRIS, sisanya pesanan biasa.
- Di D, separuh pesanan dibayar saldo dan separuh bayar di toko.
- Cache konfigurasi dibuat skrip sendiri: `config:cache` waktu itu gagal (temuan 1), dan koneksi MySQL tetap hanya diperlukan di sini.
- Koneksi MySQL dibuat tetap per worker karena keterbatasan Windows (lihat "Putaran yang dibatalkan").

## Hasil

Waktu dalam milidetik, ditulis p50 / p95 / p99. Transaksi di A adalah penjualan kasir (hanya 20 sampel per tahap, jadi p95 dan p99-nya kasar). Transaksi di C adalah pembuatan kode bayar dan pesanan.

### A: pemakaian wajar

| Worker | Pengguna | Permintaan/dtk | Baca | Transaksi | 4xx | 429 | 5xx |
|---|---|---|---|---|---|---|---|
| 10 | 50 | 9 | 26 / 58 / 88 | 71 / 107 / 111 | 0 | 0 | 0 |
| 10 | 200 | 32 | 25 / 34 / 84 | 76 / 97 / 105 | 0 | 0 | 0 |
| 10 | 500 | 78 | 26 / 37 / 94 | 75 / 94 / 125 | 0 | 0 | 0 |
| 10 | 1.000 | 154 | 29 / 71 / 115 | 91 / 159 / 171 | 0 | 0 | 0 |
| 10 | 1.200 | 186 | 31 / 95 / 132 | 92 / 209 / 229 | 0 | 0 | 0 |
| 24 | 50 | 10 | 28 / 74 / 106 | 75 / 154 / 169 | 0 | 0 | 0 |
| 24 | 200 | 33 | 27 / 39 / 94 | 79 / 104 / 106 | 0 | 0 | 0 |
| 24 | 500 | 79 | 28 / 40 / 94 | 89 / 106 / 108 | 0 | 0 | 0 |
| 24 | 1.000 | 155 | 30 / 68 / 133 | 89 / 125 / 154 | 0 | 0 | 0 |
| 24 | 1.200 | 185 | 31 / 77 / 138 | 108 / 157 / 195 | 0 | 0 | 0 |

### C: polling tiap 2 detik

| Worker | Pengguna | Permintaan/dtk | Baca | Transaksi | 4xx | 429 | 5xx |
|---|---|---|---|---|---|---|---|
| 10 | 50 | 25 | 28 / 108 / 126 | 231 / 242 / 246 | 0 | 0 | 0 |
| 10 | 200 | 100 | 27 / 40 / 113 | 236 / 321 / 336 | 0 | 0 | 0 |
| 10 | 500 | 250 | 35 / 210 / 285 | 295 / 507 / 578 | 0 | 0 | 0 |
| 10 | 1.000 | 269 | 3.390 / 5.262 / 5.473 | 5.284 / 5.603 / 5.714 | 0 | 0 | 0 |
| 10 | 1.200 | 256 | 4.495 / 7.064 / 7.202 | 6.851 / 7.371 / 7.426 | 0 | 0 | 0 |
| 24 | 50 | 25 | 28 / 107 / 126 | 234 / 332 / 341 | 0 | 0 | 0 |
| 24 | 200 | 100 | 28 / 40 / 117 | 238 / 246 / 287 | 0 | 0 | 0 |
| 24 | 500 | 250 | 34 / 784 / 881 | 287 / 1.187 / 1.349 | 0 | 0 | 0 |
| 24 | 1.000 | 290 | 3.472 / 6.282 / 9.522 | 4.152 / 7.305 / 11.971 | 0 | 0 | 5 |
| 24 | 1.200 | 260 | 3.734 / 13.583 / 13.917 | 5.405 / 14.084 / 19.400 | 0 | 0 | 6 |

Pada 1.000 pengguna dibutuhkan 500 permintaan/detik, sedangkan server hanya sanggup 269–290. Sisanya mengantre.

### Per endpoint

| Endpoint | Skenario | Permintaan/dtk | 10 worker | 24 worker |
|---|---|---|---|---|
| `GET /me` | A 1.200 | 18,7 | 25 / 82 / 131 | 26 / 66 / 129 |
| `GET /me/wallet` | A 1.200 | 18,3 | 27 / 97 / 126 | 28 / 62 / 119 |
| `GET /catalog/products` | A 1.200 | 46,2 | 35 / 98 / 129 | 38 / 87 / 146 |
| `GET /catalog/products?q=` | A 1.200 | 28,6 | 33 / 101 / 139 | 34 / 85 / 148 |
| `GET /catalog/categories` | A 1.200 | 17,8 | 22 / 89 / 140 | 23 / 66 / 126 |
| `GET /me/orders` | A 1.200 | 17,8 | 31 / 99 / 136 | 32 / 87 / 143 |
| `GET /me/savings` | A 1.200 | 17,8 | 27 / 89 / 126 | 28 / 55 / 120 |
| `GET /me/loans` | A 1.200 | 19,3 | 28 / 90 / 138 | 29 / 71 / 141 |
| `GET /products/lookup` | A 1.200 | 1,0 | 34 / 88 / 91 | 35 / 114 / 135 |
| `POST /sales/preview` | A 1.200 | 0,3 | 37 / 100 / 108 | 36 / 41 / 42 |
| `POST /sales` | A 1.200 | 0,3 | 92 / 209 / 229 | 108 / 157 / 195 |
| `GET /me/pay-tokens/{id}` | C 500 | 121,2 | 28 / 206 / 278 | 29 / 769 / 867 |
| `GET /me/orders/{id}` | C 500 | 100,1 | 35 / 214 / 289 | 36 / 791 / 884 |
| `GET /me/orders/{id}` (QRIS) | C 500 | 25,0 | 45 / 216 / 293 | 46 / 800 / 901 |
| `POST /me/pay-tokens` | C 500 | 3,9 | 295 / 507 / 578 | 287 / 1.187 / 1.349 |

Angka per endpoint untuk tahap lain ada di berkas JSON hasil tiap putaran.

### B, D, E, F, G: lonjakan

| | Worker | Jumlah | p50 / p95 / p99 | Hasil |
|---|---|---|---|---|
| B login | 10 | 1.001 | 235 / 242 / 287 | semua berhasil |
| B login | 24 | 1.001 | 242 / 254 / 313 | semua berhasil |
| D checkout | 10 | 300 | 3.268 / 5.434 / 5.695 | 98 berhasil, 202 `STOCK_INSUFFICIENT` |
| D checkout | 24 | 300 | 2.883 / 4.742 / 4.923 | 98 berhasil, 202 `STOCK_INSUFFICIENT` |
| E checkout | 10 | 100 | 2.503 / 4.398 / 4.707 | 20 berhasil, 80 `WALLET_INSUFFICIENT` |
| E checkout | 24 | 100 | 1.527 / 2.674 / 2.815 | 20 berhasil, 80 `WALLET_INSUFFICIENT` |
| F checkout | 10 | 250 | 2.911 / 4.612 / 4.950 | 50 pesanan, 200 jawaban ulangan |
| F checkout | 24 | 250 | 2.125 / 3.090 / 3.637 | 50 pesanan, 200 jawaban ulangan |
| F penjualan | 10 | 50 | 110 / 2.975 / 3.429 | 10 penjualan, 40 jawaban ulangan |
| F penjualan | 24 | 50 | 77 / 2.007 / 2.828 | 10 penjualan, 40 jawaban ulangan |
| G kode bayar | 10 | 300 | 6.117 / 10.401 / 10.738 | **28 gagal (500)** |
| G kode bayar | 24 | 300 | 7.046 / 9.914 / 10.065 | **67 gagal (500)** |

Kasir ikut mengantre saat lonjakan: 4 penjualan di D butuh 2,4–5,4 detik.

### Pemakaian sumber daya

CPU dalam persen dari 16 thread (rata-rata per tahap). Server hanya boleh memakai 12 thread, setara 75%.

| Worker | Tahap | CPU total | PHP | MySQL | RAM PHP | Koneksi MySQL (puncak) |
|---|---|---|---|---|---|---|
| 10 | A 1.200 | 36 | 20 | 4 | 551 MB | 12 |
| 10 | C 500 | 56 | 37 | 6 | 556 MB | 11 |
| 10 | C 1.000 | 67 | 45 | 7 | 556 MB | 12 |
| 24 | A 1.200 | 39 | 22 | 5 | 1.244 MB | 26 |
| 24 | C 500 | 62 | 39 | 7 | 1.255 MB | 25 |
| 24 | C 1.000 | 80 | 53 | 8 | 1.261 MB | 26 |

RAM bebas tidak pernah di bawah 2,5 GB. MySQL memakai sekitar 620–700 MB; batas bawaannya 151 koneksi.

## Kebenaran data

Diperiksa setelah D, E, dan F pada kedua putaran. Semuanya nol pelanggaran:

- stok fisik dan stok tersedia tidak minus, dan stok sama dengan jumlah mutasi (`stock:check` cocok);
- barang rebutan: 98 dipesan + 2 terjual di kasir = 100, tepat sama dengan stok awal;
- saldo tidak minus dan sama dengan ledger (`wallet:check` cocok, `GET /wallets/reconciliation` tanpa selisih);
- satu Idempotency-Key menghasilkan satu pesanan atau penjualan, dan tiap pesanan saldo tepat satu potongan;
- semua penolakan di D dan E memakai `STOCK_INSUFFICIENT` atau `WALLET_INSUFFICIENT`, tidak ada 500.

## Temuan

Temuan 1, 2, dan 4 diperbaiki pada 2026-12-24 di cabang `perbaiki/temuan-uji-beban`; buktinya di "Setelah perbaikan". Angka di bagian lain adalah hasil sebelum perbaikan. Temuan 3, 5, dan 6 dibiarkan.

### 1. Berat: `config:cache` dan `optimize` gagal, deployment berhenti di mode maintenance

- **Bukti:** `php artisan config:cache` gagal: `scramble.security_strategy.1.scheme` "is non-serializable". Penyebabnya objek `SecurityScheme::apiKey(...)` di `config/scramble.php` (`security_strategy`), ada sejak M0.
- **Dampak:** panduan deployment dan `scripts/deploy.sh` memakai `optimize`. Skrip berhenti setelah `artisan down`, sehingga aplikasi tertinggal dalam mode maintenance.
- **Usulan:** pindahkan pengaturan skema keamanan ke service provider dan biarkan config hanya berisi nilai biasa. Tambah test yang memastikan config dapat di-cache dan `openapi.json` tidak berubah.

### 2. Berat: deadlock saat beberapa anggota membuat kode bayar bersamaan

- **Bukti:** `POST /me/pay-tokens` menjawab 500 `SERVER_ERROR` pada 28 dari 300 permintaan (10 worker) dan 67 dari 300 (24 worker). Di C dengan 24 worker, 19 kali. MySQL mencatat jumlah deadlock yang sama, semuanya di indeks tabel `wallet_pay_tokens (member_id, status)`.
- **Sebab:** `PayTokenService::issue` lebih dulu membatalkan kode aktif dengan `UPDATE`. Bila tidak ada baris yang cocok, MySQL mengunci celah indeks (gap lock). Dua anggota bisa mengunci celah yang sama lalu saling menunggu saat `INSERT`. Transaksi ini tidak dicoba ulang.
- **Dampak:** anggota melihat error di depan kasir dan harus mencoba lagi. Tidak ada uang atau data yang salah. G adalah keadaan terburuk; pada polling 10 worker tidak terjadi di putaran utama.
- **Usulan:** jalankan transaksi ini dengan pembantu yang sudah dipakai checkout (`READ COMMITTED`, dicoba ulang sampai 3 kali), ditambah test konkurensi. G dijalankan ulang untuk membuktikannya.

### 3. Rendah: polling tiap 2 detik menghabiskan CPU lebih dulu

> **Koreksi 2026-12-24, setelah membaca kode frontend.** Semula dinilai sedang. Skenario C lebih berat daripada pemakaian sebenarnya: frontend tidak memantau pesanan biasa, hanya pembayaran yang sedang berlangsung (kode bayar, QR tagihan, QRIS), dan TanStack Query menghentikannya saat tab tidak tampak. Batasnya baru tercapai bila ratusan orang membayar pada saat yang sama, jadi frontend tidak perlu diubah.

- **Bukti:** tabel C. Bebannya ditentukan jumlah permintaan, bukan jumlah pengguna: 1.200 pengguna wajar hanya 186 permintaan/detik.
- **Bila kelak diperlukan, dari yang termurah:** (a) di frontend, polling melambat bertahap (2 detik pada 20 detik pertama, lalu 5 detik); (b) ukur ulang di server RS sebelum menambah worker, karena di sini 24 worker tidak menambah kapasitas berarti; (c) bila masih kurang, pindahkan sesi dan cache dari database.

### 4. Sedang: penolakan bisnis dicatat sebagai error lengkap dengan stack trace

- **Bukti:** 284 penolakan stok dan saldo menghasilkan log 4,8 MB, sekitar 17 KB per penolakan, dengan level `ERROR`.
- **Dampak:** error sungguhan seperti temuan 2 tenggelam, dan log cepat membesar saat ramai.
- **Usulan:** jangan laporkan `BusinessException` berstatus di bawah 500. Kejadian penting sudah ada di audit log.

### 5. Rendah: PIN diperiksa sambil mengunci dompet

- **Bukti:** kunci dompet adalah kunci yang paling sering masuk slow log. Pemeriksaan PIN memakan sekitar 200 ms, dan 5 checkout serentak dari anggota yang sama harus bergantian.
- **Dampak:** hanya terasa bila satu anggota mengirim beberapa permintaan sekaligus. Kunci ini juga menjaga hitungan salah PIN tetap benar.
- **Usulan:** biarkan.

### 6. Rendah: dua query melambat seiring riwayat

- **Bukti `EXPLAIN ANALYZE`:** mutasi per jenis di `GET /wallets/reconciliation` membaca seluruh ledger walau hanya untuk satu hari (5,7 ms untuk 4.359 baris). Stok tersedia di katalog membaca semua baris pesanan lama tiap produk (1,3 ms untuk 25 produk).
- **Dampak:** belum terasa pada data 90 hari. Perlambatan pada data beberapa tahun adalah perkiraan, belum diukur.
- **Usulan:** belum perlu diubah. Untuk rekonsiliasi, indeks `wallet_transactions (created_at)` bila mulai lambat.

Tidak ditemukan N+1 di 12 endpoint yang diperiksa (1–9 query per permintaan, ditambah 3 query sesi). Tidak ada query baca di slow log (> 200 ms). Isinya hanya penungguan kunci dan penulisan sesi.

## Setelah perbaikan

Dijalankan 2026-12-24 di lingkungan yang sama. Hanya G dan D yang diulang; A, B, C, E, dan F tidak.

| | Worker | Sebelum | Sesudah |
|---|---|---|---|
| G kode bayar gagal (500) | 10 | 28 dari 300 | 0 dari 300 |
| G kode bayar gagal (500) | 24 | 67 dari 300 | 0 dari 300 |
| G p50 / p95 / p99 | 10 | 6.117 / 10.401 / 10.738 | 4.523 / 8.062 / 8.320 |
| G p50 / p95 / p99 | 24 | 7.046 / 9.914 / 10.065 | 3.890 / 6.748 / 6.897 |
| Deadlock tercatat di MySQL selama G | 10 dan 24 | 28 dan 67 | 0 dan 0 |
| Log aplikasi dari 204 penolakan stok di D | 10 | ±17 KB per penolakan | kosong |

- **Temuan 1:** `php artisan optimize` berhasil. Skema cookie di dokumentasi API kini diisi `AppServiceProvider`. Dijaga `ConfigCacheTest`.
- **Temuan 2:** `PayTokenService::issue` memakai transaksi `READ COMMITTED` yang dicoba ulang, dan mengunci baris anggota lebih dulu supaya permintaan bersamaan dari satu anggota tetap menghasilkan satu kode aktif. Dijaga dua test di `WalletConcurrencyTest`.
- **Temuan 4:** `BusinessException` berstatus di bawah 500 tidak dicatat di log. Gangguan (5xx), misalnya gateway pembayaran, tetap dicatat.
- Kebenaran data tetap nol pelanggaran di ketiga putaran. Di D stok terbagi 98 dipesan + 2 terjual.

## Putaran yang dibatalkan

Putaran pertama dengan 10 worker tidak dipakai. Tahap A 1.000 dan C 500 berhenti karena error melewati 5%, tetapi penyebabnya lingkungan uji: tiap permintaan membuka koneksi baru ke PHP dan MySQL, dan Windows kehabisan port lokal (`OS 10048`). Setelah koneksi dibuat tetap, error itu hilang. Koneksi tetap ini membuat waktu sambung ke MySQL tidak ikut terukur.

Pada tahap C 1.200 dengan 24 worker, MySQL sempat berhenti menulis 2,7 detik (semua `COMMIT` menunggu bersamaan). Ini terjadi sekali dan sebabnya tidak ditelusuri, jadi p95 dan p99 tahap itu lebih buruk dari yang seharusnya.

## Yang tidak diuji

- Server RS, PHP-FPM, Linux, HTTPS, dan jaringan rumah sakit.
- Midtrans. Dengan gateway palsu, waktu tunggu jawaban Midtrans tidak ikut terukur; permintaan yang menunggu akan menahan satu worker.
- Pembayaran di kasir dengan kode bayar, QR tagihan, QRIS, dan kredit di bawah beban. Penjualan kasir di sini hanya tunai.
- Posting potong gaji, impor, ekspor laporan, dan API bridging saat anggota ramai.
- Data beberapa tahun, beban berjam-jam, dan backup yang berjalan saat ramai.
- Batas atas pemakaian wajar: pada 1.200 pengguna server belum jenuh.
