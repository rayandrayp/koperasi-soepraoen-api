# Changelog API bridging

Perubahan kontrak API bridging PUSKOPAD (`/api/bridging/v1`, `docs/bridging-openapi.json`), terbaru di atas. Perubahan yang merusak kontrak hanya lewat `/api/bridging/v2`. Penambahan field boleh terjadi di v1, dan pemanggil harus mengabaikan field yang tidak dikenal. Rancangan lengkap ada di `docs/RENCANA-BRIDGING.md`.

## 0.8.1 — 2026-12-25 (batas panggilan ditolak)

**Berubah**
- Panggilan yang ditolak (401, 403, 503) dibatasi per alamat IP, sebanyak batas per klien (60 per menit). Sesudah itu semua panggilan dari IP itu dijawab 429 `TOO_MANY_REQUESTS` dengan `Retry-After`.

**Dokumentasi**
- `work_unit` anggota: penggantian nama unit kerja tidak mengubah `updated_at`; perlu sinkron ulang berkala bila kolom ini dipakai.
- Tabel error: 405 `METHOD_NOT_ALLOWED` untuk metode selain `GET`; jawabannya sendiri tidak berubah.

## 0.8.0 — 2026-12-23 (semua angsuran sekaligus, B6)

**Baru**
- `GET /loan-installments` (cakupan `loans`) dan `GET /store/credit-installments` (cakupan `store`): angsuran semua pinjaman atau kredit belanja, kursor per `id`. Filter `overdue=1` (hanya tunggakan) dan `loan_number` / `credit_number`. Gagal potong gaji langsung terlihat di sini, padahal tidak mengubah `updated_at` pinjaman atau kreditnya.
- Contoh klien PHP untuk semua data: `docs/contoh/klien-bridging.php`.

## 0.7.0 — 2026-12-23 (kredit belanja, B4b)

**Baru** (cakupan `store`)
- `GET /store/credits`: kredit belanja, sinkron bertahap urut `updated_at, id`, termasuk yang dibatalkan (`cancelled`, sisa 0). Filter `status`, `member_number`.
- `GET /store/credits/{number}/installments`: jadwal angsuran dengan `is_overdue` dan `deduction_failure`; `meta.overdue_cutoff`.
- `GET /store/credit-payments`: pembayaran angsuran, sinkron bertahap urut `created_at, id`. Filter `credit_number`.
- `GET /store/credit-limits`: limit, terpakai, dan sisa limit semua anggota berakun aktif, dikirim utuh.
- Sandbox: tiga kredit belanja (berjalan, lunas, batal).

## 0.6.0 — 2026-12-23 (toko, B4a)

**Baru** (cakupan `store`)
- Laporan per bulan, dikirim utuh tanpa halaman, dengan `meta.period`, `meta.period_status` (`closed`/`open`), dan `meta.server_time`:
  - `GET /store/monthly?period=YYYY-MM`: penjualan per cara bayar, HPP, qty, pembelian, dan jasa.
  - `GET /store/member-purchases?period=`: rekap belanja per anggota.
  - `GET /store/products-sold?period=`: barang terjual.
  - `GET /store/purchases?period=`: faktur pembelian aktif. `payment_method` dan `due_date` selalu null.
  - `GET /store/stocktakes?period=`: barang dari opname yang dikonfirmasi.
- Bulan berjalan ditolak `PERIOD_NOT_CLOSED` (409) kecuali `include_open=1`; bulan di masa depan ditolak 422.
- `GET /store/stock`: persediaan barang aktif saat ini, kursor per barang.
- `GET /store/sales`: transaksi tanpa rincian barang, sinkron bertahap urut `updated_at, id`, `meta.server_time` dimundurkan 5 menit. Void dan retur mengirim ulang transaksinya dengan `status` baru. Filter `status`, `member_number`.
- Sandbox: transaksi toko tiga bulan (tunai dan saldo anggota), satu retur, satu void, satu pembelian, dan satu opname.

## 0.5.0 — 2026-12-23 (celah sinkron dan field USIPA)

**Diperbaiki**
- `GET /members` dan `GET /loans`: `meta.server_time` dimundurkan 5 menit, seperti mutasi simpanan dan pembayaran pinjaman. Sebelumnya perubahan yang baru selesai disimpan sesudah sinkron (mis. posting potong gaji) bisa terlewat. Sebagian baris kini terkirim ulang; upsert menurut `id` tetap aman. Pemanggil yang sudah menyinkronkan dengan versi lama sebaiknya mengulang satu sinkron penuh.

**Baru**
- `GET /loans`: `submitted_at`, `insurance_fee` (selalu 0), `usipa_payment_type` (selalu `PG`).
- `GET /savings/balances`: `usipa_limit` (Limit USIPA).

## 0.4.0 — 2026-12-23 (pinjaman dan daftar potongan, B3)

**Baru** (cakupan `loans`)
- `GET /loans`: pinjaman yang sudah cair (`active`, `paid_off`), sinkron bertahap urut `updated_at, id`. Field `id`, `number`, `legacy_number`, data anggota, `amount`, `tenor`, `interest_rate_bp`, `admin_fee`, `status`, `total_interest`, `principal_paid`, `interest_paid`, `remaining_principal`, `remaining_interest`, `installments_paid`, `disbursed_at`, `paid_off_at`, `updated_at`. Filter `status`, `member_number`.
- `GET /loans/{number}/installments`: jadwal angsuran (`number`, `period`, `principal`, `interest`, `total`, `paid_at`, `payment_id`, `payment_type`, `is_overdue`, `deduction_failure`); `meta.overdue_cutoff`. 404 bila nomor tidak ada atau pinjaman belum cair.
- `GET /loan-payments`: pembayaran pinjaman, sinkron bertahap urut `created_at, id`, `meta.server_time` dimundurkan 5 menit. Filter `loan_number`.

**Baru** (cakupan `deductions`)
- `GET /deductions?period=YYYY-MM`: daftar potongan per anggota (simpanan wajib, angsuran per pinjaman, angsuran kredit belanja per kredit, total), sama dengan berkas daftar potongan. `meta.period_status` `closed`/`open`, `meta.totals`, dan `meta.realization`. Realisasi hanya untuk periode `closed`. Kursor per baris daftar.
- Kode error baru `PERIOD_NOT_CLOSED` (409): periode belum diposting; kirim `include_open=1` untuk angka sementara.
- Sandbox: enam pinjaman (satu lunas), periode bulan lalu yang sudah diposting dengan satu angsuran gagal potong, dan daftar potongan bulan berjalan yang masih `open`.

## 0.3.0 — 2026-12-23 (simpanan, B2)

**Baru** (cakupan `savings`)
- `GET /savings/balances`: saldo `pokok`, `wajib`, `sukarela`, `total` per anggota beserta `member_id`, `member_number`, `usipa_customer_id`, `name`. Tanpa `as_of` = saldo saat ini; `as_of=YYYY-MM-DD` = saldo akhir tanggal itu (WIB) dari mutasi, tidak boleh di masa depan. Halaman berkursor urut `member_id` (`cursor`, `limit`), tanpa `updated_since`. Filter `membership_status`. `meta.as_of` mengulang tanggal yang dipakai.
- `GET /savings/transactions`: mutasi simpanan, sinkron bertahap urut `created_at, id` (`updated_since`, `cursor`, `limit`). Field `id`, `number`, `member_id`, `member_number`, `usipa_customer_id`, `kind`, `type`, `amount`, `balance_after`, `reversed_transaction_id`, `description`, `created_at`. Filter `member_number`, `kind`. `meta.server_time` dimundurkan 5 menit; upsert menurut `id`.
- Sandbox: anggota sandbox kini punya simpanan (saldo awal bertanggal sebulan sebelum reset, setoran, dan satu koreksi).

## 0.2.0 — 2026-12-22 (anggota dan master, B5)

Panduan untuk tim PUSKOPAD: `docs/KONTRAK-INTEGRASI-PUSKOPAD.md`.

**Baru** (cakupan `members`)
- `GET /members`: sinkron bertahap. Parameter `updated_since` (inklusif), `cursor`, dan `limit` (1–500, bawaan 100), urut `updated_at, id`. Respons `{data, meta: {next_cursor, has_more, server_time}}`. Filter `membership_status`.
- `GET /members/{member_number}`: satu anggota; 404 `NOT_FOUND` bila NRP tidak ada.
- Field anggota: `id`, `member_number`, `usipa_customer_id`, `name`, `rank_id`, `rank`, `satker_id`, `satker`, `work_unit`, `membership_status`, `account_status`, `phone`, `joined_at`, `updated_at`.
- `GET /master/ranks` (`id`, `name`, `sort_order`, `is_active`, `updated_at`) dan `GET /master/satkers` (`id`, `name`, `is_active`, `updated_at`), termasuk yang nonaktif.
- Kursor yang tidak valid ditolak dengan 422 `VALIDATION_FAILED` pada field `cursor`.
## 0.1.0 — 2026-12-22 (fondasi, B1)

**Autentikasi dan pengamanan** (berlaku di semua endpoint)
- Header `Authorization: Bearer <token>`. Token milik klien integrasi dan berbentuk `<id>|<prefix>…`, dengan prefix lingkungan `rstdev_` di dev atau `rstprod_` di prod. Kirim token utuh, termasuk `<id>|`.
- IP pemanggil harus terdaftar di klien (IP atau CIDR).
- Batas permintaan per klien: `BRIDGING_RATE_PER_MINUTE` per menit (bawaan 60).
- Error:
  - 401 `INTEGRATION_UNAUTHENTICATED`: token tidak ada, tidak dikenal, dicabut, atau kedaluwarsa, atau kliennya dicabut.
  - 403 `INTEGRATION_FORBIDDEN_IP`: IP tidak terdaftar.
  - 403 `INTEGRATION_SCOPE_MISSING`: token tidak punya cakupan endpoint.
  - 429 `TOO_MANY_REQUESTS`.
  - 503 `INTEGRATION_DISABLED`: API dimatikan koperasi.
- Setiap respons membawa header `X-Request-Id`. Sertakan saat melaporkan masalah.
- Setiap panggilan dicatat di log akses koperasi.

**Endpoint**
- `GET /ping`: `client`, `environment` (`sandbox`/`production`), `scopes`, `token_expires_at`, `server_time`, `api_version`. Tidak butuh cakupan.
