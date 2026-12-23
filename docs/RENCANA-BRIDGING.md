# Rencana API bridging PUSKOPAD dan lingkungan dev/prod

Disusun 22 Desember 2026. Status: **disetujui pemilik proyek 22 Desember 2026**, dengan usulan bawaan untuk keputusan terbuka K3–K8 (§9). Dokumen ini merinci Bagian B `docs/RENCANA-PUSKOPAD.md` dan menggantikannya. Bagian A (ekspor berkas, E1–E3) sudah selesai.

Aturan kerja tetap mengikuti `docs/spec.md`:
- Rencana disetujui dulu, baru kode ditulis.
- Satu milestone per sesi.
- Test, Pint, dan Larastan dijalankan sebelum menyatakan selesai.
- Keputusan dicatat di `docs/ASUMSI.md`. Perubahan kontrak dicatat di `docs/CHANGELOG-API.md` (API utama) dan `docs/CHANGELOG-BRIDGING.md` (baru, API bridging).
- Tidak ada dependensi baru. Semua yang dibutuhkan sudah ada: Sanctum 4, Scramble 0.13, openspout.

## 1. Tujuan dan batas

Aplikasi PUSKOPAD (modul USIPA dan Toko di `rst.primkopadkodamv.com`) **mengambil** data dari aplikasi koperasi RST lewat API baca-saja:
- Aplikasi RST tetap menjadi sumber kebenaran.
- PUSKOPAD memanggil API secara terjadwal (*pull*).
- API bridging **tidak pernah mengubah data** RST, dan RST tidak menulis ke PUSKOPAD lewat jalur ini.
- Jalur berkas Excel (E3) tetap ada sebagai cadangan, selama integrasi belum berjalan atau sedang gangguan.

Di luar rencana ini:
- *Push*/webhook ke PUSKOPAD (keputusan terbuka K3).
- Penulisan balik dari PUSKOPAD, misalnya ID Pelanggan USIPA. Untuk sementara ID itu diisi admin RST atau lewat impor anggota.
- Fitur yang belum ada di RST: kredit belanja, kupon, Toko Sekunder, titipan. Endpoint-nya ditambah di milestone fitur masing-masing.

## 2. Kebutuhan data PUSKOPAD dan sumbernya di RST

Daftar ini disusun dari modul PUSKOPAD, template impor USIPA (RENCANA-PUSKOPAD A.5), dan format laporan toko (`docs/referensi/format-laporan-toko-puskopad.md`). Daftar ini **masih dugaan** sampai PUSKOPAD mengonfirmasi kebutuhannya (K1).

| Modul PUSKOPAD | Data yang dibutuhkan | Sumber di RST | Celah |
|---|---|---|---|
| USIPA – Anggota | NRP, ID Pelanggan, nama, pangkat, satker, status keanggotaan, tanggal masuk, telepon | `members` (+ `ranks`, `satkers`), selesai di U1 | Email, tempat/tanggal lahir, alamat, jenis kelamin, dan agama belum disimpan (K4). Limit USIPA dihitung dari plafon pinjaman, seperti di berkas E3 |
| USIPA – Simpanan | Saldo pokok/wajib/sukarela per anggota; mutasi simpanan | `savings_accounts`, `savings_transactions` | Tidak ada |
| USIPA – Pinjaman | Pokok, tenor, bunga, biaya admin, status, sisa pokok/bunga, jadwal dan pembayaran angsuran | `loans`, `loan_installments`, `loan_payments` | Asuransi (biaya, metode, sisa) dan Jenis Bayar BS/PG belum ada (K5) |
| USIPA – Tagihan | Daftar potongan per periode (wajib + angsuran) dan realisasinya | `savings_loan_postings` dan turunannya | Kredit belanja belum ada (fitur baru) |
| Toko – Laporan | Rekap bulanan, rekap belanja anggota, barang terjual, transaksi, persediaan, pembelian, opname | `ReportService` dan `StoreReportController` (E2) | Kredit dan kupon bernilai 0 sampai fiturnya ada |
| Toko – Kasir | Transaksi penjualan (ringkasan, opsional per item) | `sales`, `sale_items`, `sale_payments` | Tidak ada |

## 3. Arsitektur

```
PUSKOPAD (server)  ──HTTPS + Bearer token──▶  Apache ──▶  Laravel /api/bridging/v1/*
                                                          ├─ middleware: token klien, IP, cakupan, throttle, log akses
                                                          ├─ controller baca-saja (namespace Bridging)
                                                          └─ query bersama ReportService/Service yang sudah ada
```

- Prefix **`/api/bridging/v1`**, terpisah dari `/api/v1` yang dipakai frontend. Rute di berkas baru `routes/bridging.php`, didaftarkan di `bootstrap/app.php`.
- Controller di `App\Http\Controllers\Bridging\*`, resource di `App\Http\Resources\Bridging\*`. Resource bridging **tidak memakai ulang** resource frontend, supaya perubahan layar frontend tidak mengubah kontrak dengan PUSKOPAD.
- Angka diambil dari query yang sama dengan laporan dan ekspor. Bila logika masih ada di controller, logika itu dipindah dulu ke service (misalnya `ReportService`), tanpa mengubah perilaku API utama.

### 3.1 Autentikasi: klien integrasi + token Sanctum

Pemeriksaan kode: `personal_access_tokens` **belum ada**. Migrasinya hanya ada di `vendor/laravel/sanctum` dan belum diterbitkan, dan `User` belum memakai `HasApiTokens`. Catatan di RENCANA-PUSKOPAD B.2 yang menyebut tabel itu "sudah terpasang" keliru.

Rancangan:
- Terbitkan migrasi `personal_access_tokens` milik Sanctum (`php artisan vendor:publish --tag=sanctum-migrations`). Ini bukan dependensi baru.
- Model baru `IntegrationClient` memakai `HasApiTokens`. Token milik klien, bukan milik user, sehingga token tidak bisa dipakai di API frontend, yang memeriksa peran user.
- Tabel `integration_clients`: `name`, `environment_note`, `status` (`active`/`revoked`), `allowed_ips` (JSON; daftar IP/CIDR), `last_used_at`, `created_by`, timestamps.
- Ability token = cakupan: `bridging:members`, `bridging:savings`, `bridging:loans`, `bridging:deductions`, `bridging:store`, dan `bridging:members.personal` untuk data pribadi (bila K4 disetujui).
- Prefix token lewat `SANCTUM_TOKEN_PREFIX` (sudah didukung Sanctum 4): `rstdev_` di dev, `rstprod_` di prod. Token yang salah lingkungan mudah dikenali, juga oleh pemindai rahasia.
- Token punya masa berlaku (default 365 hari, bisa diubah), hanya ditampilkan sekali saat dibuat, dan bisa dicabut.
- Guard: middleware `bridging.client` memakai `auth:sanctum`, lalu memastikan pemilik token adalah `IntegrationClient` aktif. Token milik `User` ditolak.

### 3.2 Pengamanan lain

| Lapisan | Aturan |
|---|---|
| IP | Middleware `bridging.ip` menolak IP di luar `allowed_ips` (`INTEGRATION_FORBIDDEN_IP`). Daftar kosong berarti semua ditolak. Di dev boleh berisi `0.0.0.0/0` agar PUSKOPAD bisa mencoba dari mana saja; di prod nilai itu ditolak saat disimpan. |
| Cakupan | `bridging.scope:members` dan seterusnya (`INTEGRATION_SCOPE_MISSING`, 403) |
| Rate limit | `throttle:bridging`, 60 permintaan/menit per klien (`BRIDGING_RATE_PER_MINUTE`) |
| HTTPS | Penjaga production yang ada sudah menolak `APP_URL` non-https |
| Log akses | Tabel `integration_access_logs`: klien, token id, metode, path, parameter query, status HTTP, jumlah baris, durasi, IP, `X-Request-Id`, waktu. Retensi 365 hari (`BRIDGING_LOG_KEEP_DAYS`), dibersihkan lewat tugas terjadwal |
| Data minimal | Tanpa password, PIN, saldo dompet belanja, atau data pembayaran QRIS. Data pribadi hanya dengan cakupan `members.personal` |
| Saklar | `BRIDGING_ENABLED=false` membuat semua rute bridging menjawab 503 `INTEGRATION_DISABLED`. Dipakai saat insiden tanpa perlu deploy |

## 4. Konvensi kontrak

- JSON, UTF-8. Uang berupa integer rupiah. Waktu dalam ISO 8601 UTC. Data bulanan memakai `period` `YYYY-MM` (WIB).
- Setiap baris membawa `id` RST, `member_number` (NRP), dan `usipa_customer_id`.
- **Sinkron bertahap:** `?updated_since=<ISO>&cursor=<opaque>&limit=<1..500>`. Urutan stabil (`updated_at, id`), dengan respons `{ data: [...], meta: { next_cursor, has_more, server_time } }`. PUSKOPAD menyimpan `server_time` sebagai `updated_since` berikutnya. Kursor dipakai karena paginasi halaman bisa melompati baris bila data berubah di tengah sinkron.
- Tabel ledger (`savings_transactions`, `loan_payments`) tidak punya `updated_at` karena barisnya tidak pernah berubah. Sinkronnya memakai `created_at, id`. Koreksi muncul sebagai baris pembalik baru (`reversed_transaction_id`), bukan perubahan baris lama.
- Perubahan nama di master pangkat/satker tidak mengubah `members.updated_at`. Karena itu tersedia endpoint master tersendiri, dan PUSKOPAD mencocokkan pangkat lewat `rank_id`.
- Data per periode membawa `period_status`: `open` (sementara) atau `closed` (sudah diposting/final). Endpoint yang hanya bermakna untuk periode final menolak periode terbuka dengan `PERIOD_NOT_CLOSED`, kecuali diberi `?include_open=1`.
- Format error sama dengan API utama: `{ message, code, errors }`. Kode baru: `INTEGRATION_UNAUTHENTICATED`, `INTEGRATION_FORBIDDEN_IP`, `INTEGRATION_SCOPE_MISSING`, `INTEGRATION_DISABLED`, `PERIOD_NOT_CLOSED`.
- Versi: perubahan yang merusak kontrak hanya lewat `/api/bridging/v2`. Penambahan field boleh di v1, dan PUSKOPAD harus mengabaikan field yang tidak dikenal.
- **OpenAPI terpisah:** Scramble 0.13 mendukung `Scramble::registerApi('bridging', ['api_path' => 'api/bridging/v1', ...])` dan `php artisan scramble:export --api=bridging` (sudah diperiksa di `vendor/dedoc/scramble`). Hasilnya `docs/bridging-openapi.json`, diperiksa CI seperti `openapi.json`. Dokumentasi interaktif hanya disajikan di dev.

## 5. Daftar endpoint

| Cakupan | Endpoint | Isi | Sumber |
|---|---|---|---|
| — | `GET /ping` | `client`, `environment` (`sandbox`/`production`), `scopes`, `server_time`, `api_version` | — |
| members | `GET /members` | id, member_number, usipa_customer_id, name, rank_id, rank, satker_id, satker, work_unit, membership_status, account_status, phone, joined_at, updated_at. Filter `updated_since`, `membership_status` | `members` |
| members | `GET /members/{member_number}` | satu anggota | `members` |
| members | `GET /master/ranks`, `GET /master/satkers` | master pangkat dan satker | `ranks`, `satkers` |
| savings | `GET /savings/balances?as_of=YYYY-MM-DD` | saldo pokok/wajib/sukarela per anggota pada tanggal itu (dihitung dari ledger bila `as_of` lampau) | `SavingsLedger` |
| savings | `GET /savings/transactions?updated_since=` | mutasi: number, member_number, kind, type, amount, balance_after, reversed_transaction_id, description, created_at | `savings_transactions` |
| loans | `GET /loans?updated_since=` | number, legacy_number, member_number, amount, tenor, interest_rate_bp, admin_fee, status, total_interest, principal_paid, interest_paid, remaining_principal, remaining_interest, installments_paid, disbursed_at, paid_off_at | `loans` + `LoanCalculator` |
| loans | `GET /loans/{number}/installments` | jadwal: number, period, principal, interest, paid_at | `loan_installments` |
| loans | `GET /loan-payments?updated_since=` | pembayaran: loan_number, type, principal, interest, created_at | `loan_payments` |
| deductions | `GET /deductions?period=` | per anggota: wajib, angsuran (per pinjaman), total tagihan, realisasi, status gagal potong. Ditambah `period_status` | `SavingsLoanPostingService` (angka sama dengan `deduction-list.csv`) |
| store | `GET /store/monthly?period=` | rekap bulanan toko | `StoreReportController::monthly` → service |
| store | `GET /store/member-purchases?period=` | rekap belanja per anggota | sama dengan E2 |
| store | `GET /store/products-sold?period=` | barang terjual | `ReportService` |
| store | `GET /store/sales?updated_since=&include=items` | transaksi: nomor struk, waktu, kasir, member_number, total, pembayaran per metode, status (void/retur), item bila diminta | `sales` |
| store | `GET /store/stock?as_of=` | persediaan: kode, barcode, nama, kategori, stok, satuan, HPP, HPJ | `StockLedger` |
| store | `GET /store/purchases?period=` | riwayat belanja barang (kulakan) | `purchases` |
| store | `GET /store/stocktakes?period=` | riwayat opname | E2 |

Total sekitar 17 endpoint. Jumlahnya akan dipangkas setelah PUSKOPAD mengonfirmasi data yang benar-benar dipakai (K1).

## 6. Lingkungan dev dan prod

### 6.1 Bentuk

| | **Dev / sandbox** | **Prod** |
|---|---|---|
| Untuk | Integrasi dan uji coba oleh tim PUSKOPAD; uji rilis sebelum ke prod | Data nyata |
| Domain (contoh) | `dev.koperasi.example` | `koperasi.example` |
| Base URL bridging | `https://dev.koperasi.example/api/bridging/v1` | `https://koperasi.example/api/bridging/v1` |
| Kode | cabang `main` | tag rilis `vX.Y.Z` |
| Database | `koperasi_dev`, user DB terpisah | `koperasi`, user DB terpisah |
| Data | **Sintetis saja**, dari `DemoSeeder` + `BridgingSandboxSeeder` (baru) | Data koperasi |
| `APP_ENV` / `APP_DEBUG` | `staging` / `false` | `production` / `false` |
| `SANCTUM_TOKEN_PREFIX` | `rstdev_` | `rstprod_` |
| `BRIDGING_ENVIRONMENT` | `sandbox` | `production` |
| IP yang diizinkan | boleh luas (mis. `0.0.0.0/0`) | hanya IP server PUSKOPAD |
| Payment gateway | `fake` atau Midtrans sandbox | Midtrans produksi |
| Dokumentasi interaktif | `/docs/api`, `/docs/bridging` aktif | nonaktif |
| Backup | harian, retensi 3 hari | harian, retensi 14 hari + salinan luar server |
| Reset data | `php artisan bridging:sandbox-reset` (menolak berjalan di production) | tidak ada |

Usulan: **satu VPS dengan dua instans** (direktori, database, user DB, pool PHP-FPM, cron, dan queue worker terpisah). Alasannya, skala koperasi kecil dan spec melarang infrastruktur berlebihan. Bila beban dev mengganggu prod, dev dipindah ke VPS kecil tersendiri tanpa perubahan kode.

Prinsip pemisahan:
- **Tidak ada data pribadi nyata di dev.** Dev tidak pernah diisi dari backup prod. Kalau perlu data mirip asli, buat salinan yang dianonimkan lewat command terpisah (di luar rencana ini).
- Token, kunci aplikasi, password DB, dan klien integrasi **berbeda** per lingkungan. Token dev tidak berlaku di prod, karena database dan tabel tokennya terpisah.
- `GET /ping` selalu menyebut `environment`, supaya PUSKOPAD bisa memeriksa bahwa mereka memanggil lingkungan yang benar.
- Penjaga production yang ada diperluas: di production, API menolak melayani bila `BRIDGING_ENVIRONMENT≠production` atau `SANCTUM_TOKEN_PREFIX` diawali `rstdev_`.

### 6.2 Data sandbox

`BridgingSandboxSeeder` (menolak berjalan di production) mengisi data yang cukup untuk menguji semua endpoint:
- 50 anggota dengan keempat status keanggotaan, NRP 18 digit maupun pendek, dan sebagian tanpa `usipa_customer_id`;
- saldo awal simpanan, setoran, dan satu baris pembalik;
- pinjaman aktif, lunas, dan menunggak, serta satu periode potongan `closed` dan satu `open`;
- transaksi toko tiga bulan terakhir, termasuk void dan retur.

`bridging:sandbox-reset` mengosongkan database dev, menjalankan migrasi dan seeder, lalu membuat ulang klien "PUSKOPAD Sandbox". Token baru hanya ditampilkan di terminal.

### 6.3 Alur rilis

```
cabang fitur ──PR──▶ main ──(otomatis/manual)──▶ DEV ──uji + persetujuan──▶ tag vX.Y.Z ──▶ PROD
```

1. PR ke `main`. CI yang ada (Pint, Larastan, Pest, `openapi.json` sesuai kode) ditambah satu pemeriksaan: `docs/bridging-openapi.json` sesuai kode.
2. Setelah merge, deploy ke dev dengan skrip `scripts/deploy.sh dev`.
3. Uji di dev: smoke test `scripts/bridging-smoke.sh <base-url> <token>` (curl ke `/ping` dan tiap endpoint, memeriksa status 200 dan bentuk JSON), ditambah uji dari pihak PUSKOPAD bila kontrak berubah.
4. Rilis ke prod: buat tag `vX.Y.Z`, lalu jalankan `scripts/deploy.sh prod vX.Y.Z`. Skrip menjalankan `down` → checkout tag → `composer install --no-dev` → `migrate --force` → `optimize` → `up` → restart queue → `curl /health`.
5. Rollback: `scripts/deploy.sh prod <tag-sebelumnya>`. Migrasi dibuat aditif (tidak menghapus kolom dalam rilis yang sama), sehingga kode lama tetap berjalan di skema baru.

Skrip deploy berupa bash biasa di repo dan dijalankan di server lewat SSH. Deploy otomatis dari GitHub Actions ke dev **opsional** (K7), karena butuh kunci SSH disimpan di GitHub Secrets.

### 6.4 Perubahan berkas untuk lingkungan

- `.env.example`: blok baru `BRIDGING_ENABLED`, `BRIDGING_ENVIRONMENT`, `BRIDGING_RATE_PER_MINUTE`, `BRIDGING_LOG_KEEP_DAYS`, `BRIDGING_TOKEN_TTL_DAYS`, `SANCTUM_TOKEN_PREFIX`, `SCRAMBLE_DOCS_ENABLED`.
- `config/koperasi.php`: blok `bridging`.
- `docs/DEPLOYMENT.md`: bagian baru "Dua lingkungan (dev dan prod)", berisi server block Nginx kedua, pool PHP-FPM kedua, cron dan supervisor kedua, serta tabel `.env` per lingkungan.
- `scripts/deploy.sh`, `scripts/bridging-smoke.sh`.

## 7. Pengelolaan klien oleh admin (API utama)

Endpoint admin di `/api/v1` (peran admin, tercatat di audit log):
- `GET/POST /integration-clients`, `GET/PATCH /integration-clients/{id}` (nama, IP, status);
- `POST /integration-clients/{id}/tokens` (buat token dengan cakupan dan masa berlaku; token tampil sekali);
- `DELETE /integration-clients/{id}/tokens/{tokenId}` (cabut);
- `GET /integration-clients/{id}/access-logs` (filter tanggal, status, endpoint; ekspor csv/xlsx/pdf memakai lapisan ekspor yang ada).

Juga tersedia command untuk server: `bridging:client-create`, `bridging:token-issue`, `bridging:token-revoke`. Frontend menyusul dengan layar "Integrasi PUSKOPAD" (rencana frontend).

## 8. Milestone

Prasyarat: U1 sudah di-merge (#29), begitu pula E3 (#30).

| # | Milestone | Isi | Selesai bila |
|---|---|---|---|
| **B0** | Lingkungan dev/prod | Blok konfigurasi `bridging`, penjaga production diperluas, `DEPLOYMENT.md` dua lingkungan, `scripts/deploy.sh`, dev terpasang di server | Dev dan prod berjalan berdampingan; `/health` keduanya `ok`; test penjaga production hijau |
| **B1** | Fondasi bridging | Migrasi token Sanctum, `integration_clients`, `integration_access_logs`, middleware (klien, IP, cakupan, saklar), throttle, `GET /ping`, OpenAPI bridging terbit + cek CI, endpoint admin dan command klien/token | Test: token user ditolak, token tanpa ability ditolak, IP asing ditolak, token dicabut/kedaluwarsa ditolak, saklar mati → 503, setiap akses tercatat |
| **B2** | Anggota dan simpanan | `/members`, master, `/savings/*`, kursor dan `updated_since` | Test sinkron bertahap (baris berubah di tengah sinkron tidak terlewat); saldo = laporan simpanan; saldo `as_of` lampau = jumlah ledger |
| **B3** | Pinjaman dan potongan | `/loans`, angsuran, pembayaran, `/deductions` | Angka potongan = `deduction-list.csv` periode yang sama; periode `open` diberi tanda |
| **B4** | Toko | `/store/*` | Angka = ekspor E2 untuk periode yang sama (test membandingkan keduanya) |
| **B5** | Paket untuk PUSKOPAD | `BridgingSandboxSeeder`, `bridging:sandbox-reset`, `bridging-smoke.sh`, dokumen kontrak integrasi bahasa Indonesia (alur sinkron, contoh curl dan PHP, kode error, prosedur token dan rotasi) | PUSKOPAD berhasil memanggil semua endpoint di dev; checklist go-live prod disetujui pengurus |

Perkiraan: B0 dan B1 masing-masing satu sesi; B2–B4 masing-masing satu sesi; B5 satu sesi ditambah waktu tunggu dari pihak PUSKOPAD.

Urutan yang disarankan: **B0 → B1 → B5 (sandbox lebih dulu, dengan `/ping` dan `/members`) → B2 → B3 → B4.** Dengan urutan ini PUSKOPAD bisa mulai membangun pemanggilnya sejak B1, sementara endpoint lain menyusul.

**Server (23 Desember 2026, keputusan pemilik proyek).** Dev dan prod dipasang di server RS yang dipakai bersama (Ubuntu, Apache), folder `koperasi`, `koperasi-api`, dan `koperasi-api-dev`. Ini menggantikan usulan VPS dan Nginx di §6; panduannya `docs/DEPLOYMENT.md`.

**Pelaksanaan B6 (23 Desember 2026), siap dipakai PUSKOPAD.** Selesai: `/loan-installments` dan `/store/credit-installments` (tunggakan tanpa memanggil jadwal satu per satu), contoh klien PHP `docs/contoh/klien-bridging.php`, dan daftar pertanyaan `docs/PERTANYAAN-PUSKOPAD.md`. Rincian di `docs/ASUMSI.md` bagian B6.

**Pelaksanaan B4b (23 Desember 2026), sebelum K1 terjawab.** Selesai: `/store/credits`, `/store/credits/{number}/installments`, `/store/credit-payments`, `/store/credit-limits`, dan kredit di sandbox. Semua endpoint yang direncanakan sudah ada; sisanya keputusan §9 dan checklist go-live. Rincian di `docs/ASUMSI.md` bagian B4b.

**Pelaksanaan B4a (23 Desember 2026), sebelum K1 terjawab.** Selesai: tujuh endpoint `/store/*` di §5 dan data toko sandbox. Berbeda dari §5: `/store/sales` tanpa `include=items` dan `/store/stock` tanpa `as_of`. B4b (berikutnya): kredit belanja (daftar, jadwal, pembayaran). Rincian di `docs/ASUMSI.md` bagian B4a.

**Pelaksanaan B3 (23 Desember 2026), sebelum K1 terjawab.** Selesai: `/loans`, `/loans/{number}/installments`, `/loan-payments`, `/deductions` (dengan `PERIOD_NOT_CLOSED` dan `include_open`), data pinjaman dan potong gaji sandbox, dan smoke script. Rincian di `docs/ASUMSI.md` bagian B3.

**Pelaksanaan B2 (23 Desember 2026), sebelum K1 terjawab** atas keputusan pemilik proyek. Selesai: `/savings/balances` (saldo saat ini atau `as_of`, kursor per anggota) dan `/savings/transactions` (sinkron `created_at, id`, `server_time` mundur 5 menit), data simpanan sandbox, dan smoke script. Rincian di `docs/ASUMSI.md` bagian B2.

**Pelaksanaan B5 (22 Desember 2026), sebelum B2–B4.** Selesai: `/members`, `/members/{member_number}`, `/master/ranks`, `/master/satkers`, `BridgingSandboxSeeder` (anggota saja), `bridging:sandbox-reset`, `scripts/bridging-smoke.sh`, dan `docs/KONTRAK-INTEGRASI-PUSKOPAD.md`. Data sandbox untuk simpanan, pinjaman, dan toko ditambahkan di B2–B4. Kriteria "PUSKOPAD berhasil memanggil di dev" dan persetujuan checklist go-live menunggu pihak luar.

**Pelaksanaan B1 (22 Desember 2026).** Log akses dilihat lewat `GET /integration-access-logs` (semua klien, filter `integration_client_id`/`unauthenticated`), bukan per klien, agar panggilan tanpa token sah ikut terlihat. Bentuk token mengikuti Sanctum, `<id>|<prefix>…`, sehingga prefix lingkungan berada setelah ID. Rincian di `docs/ASUMSI.md` bagian B1.

**Pelaksanaan B0 (22 Desember 2026).** Kode B0 hanya memuat konfigurasi yang langsung dipakai: `BRIDGING_ENVIRONMENT`, `SANCTUM_TOKEN_PREFIX` (sudah ada di `config/sanctum.php`), dan `SCRAMBLE_DOCS_ENABLED`. Saklar, rate limit, retensi log, dan masa berlaku token ditambahkan di B1 bersama kode yang memakainya. Pemasangan instans dev di server dikerjakan pemilik proyek mengikuti `docs/DEPLOYMENT.md` §12.

### Checklist go-live prod

- Perjanjian kerja sama atau persetujuan tertulis pengurus untuk berbagi data anggota.
- IP server PUSKOPAD terdaftar; token prod diserahkan lewat saluran aman (bukan chat/email biasa) dan dicatat penerimanya.
- Uji di dev lolos untuk semua endpoint yang dipakai PUSKOPAD.
- Pemantau uptime untuk `/api/bridging/v1/ping` memakai token pemantau dengan cakupan kosong.
- Prosedur insiden: matikan saklar `BRIDGING_ENABLED`, cabut token, periksa log akses.

## 9. Keputusan terbuka

| # | Pertanyaan | Usulan bila belum dijawab |
|---|---|---|
| K1 | Data apa yang benar-benar dipakai PUSKOPAD, dan seberapa sering? Siapa kontak teknisnya? | **Belum terjawab.** Pemilik proyek memutuskan B2–B4 tetap dikerjakan. Pertanyaannya siap dikirim: `docs/PERTANYAAN-PUSKOPAD.md` |
| K2 | IP server PUSKOPAD (dev dan prod) | Wajib sebelum token prod |
| K3 | Perlukah *push*/webhook ke PUSKOPAD? | Tidak di v1 |
| K4 | Data pribadi USIPA (email, tempat/tanggal lahir, alamat, jenis kelamin, agama, Limit USIPA): disimpan di RST dan dikirim? | Tidak, sampai ada dasar hukumnya; bila ya, jadi milestone U2 dengan cakupan `members.personal` |
| K5 | Asuransi pinjaman dan Jenis Bayar BS/PG belum ada di RST. Ditambahkan? | Mengikuti berkas E3: asuransi 0, Jenis Bayar `PG` (kontrak 0.5.0) |
| K6 | Domain dev dan prod yang dipakai, dan satu VPS atau dua? | Terjawab sebagian: server RS bersama, subdomain `dev.`. Domain belum ditentukan; dokumen memakai `koperasi.example` |
| K7 | Deploy otomatis `main` → dev lewat GitHub Actions (kunci SSH di Secrets)? | Manual dengan `scripts/deploy.sh` dulu |
| K8 | Masa berlaku token dan jadwal rotasi | 365 hari, rotasi tahunan dengan masa tumpang-tindih 14 hari |

## 10. Risiko

- **PUSKOPAD tidak membangun pemanggil.** B2–B4 jadi tidak terpakai. Karena itu B2–B4 sebaiknya baru dikerjakan setelah K1 terjawab.
- **Angka beda antara API dan berkas ekspor.** Dicegah dengan query bersama dan test pembanding (B3, B4).
- **Kebocoran token.** Dibatasi dengan batas IP, cakupan, masa berlaku, prefix lingkungan, log akses, dan saklar.
- **Data pribadi di dev.** Dicegah dengan aturan "dev hanya data sintetis" dan seeder yang menolak production.
