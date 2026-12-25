# Changelog API

Semua perubahan kontrak API (`openapi.json`) dicatat di sini, terbaru di atas.

## 0.28.1 — 2026-12-25 (nama pengguna di audit login)

**Baru**
- Audit `auth.login_limited` dengan `scope` = `account` kini memuat `new_values.username` (NRP untuk anggota). Baris yang tercatat sebelumnya tidak punya kolom ini.

**Yang perlu disesuaikan di frontend**
- Tidak wajib. `ip_address` di log audit sudah dikirim sejak dulu dan berguna ditampilkan untuk aksi ini.

## 0.28.0 — 2026-12-25 (keamanan login)

**Berubah**
- `POST /auth/login`: login gagal kini juga dibatasi 60 per IP (`LOGIN_FAILURES_PER_IP`) dan 60 per akun dalam 10 menit. Lewat dari itu dijawab 429 `TOO_MANY_REQUESTS` dengan `Retry-After` paling lama 600 detik, juga bila passwordnya benar.
- `POST /auth/change-password`: password baru ditolak (422, `errors.password`) bila memuat NRP atau username, atau berupa kata umum yang ditambah angka (mis. `password123`). Password yang sudah dipakai tidak berubah.

**Baru**
- Aksi audit `auth.login_limited`; `new_values.scope` = `ip` atau `account`.

**Yang perlu disesuaikan di frontend**
- Halaman masuk: saat 429, tampilkan lama tunggu dari `Retry-After` (bisa sampai 10 menit).
- Halaman ganti password dan slip password: tambahkan peringatan "Jangan pakai password SIMRS".
- Beri label untuk aksi audit `auth.login_limited`.

## 0.27.0 — 2026-12-25 (token integrasi yang hampir habis)

**Baru**
- Token klien integrasi: `expires_soon` (boolean), true bila token masih berlaku tetapi kedaluwarsa dalam 30 hari.

**Berubah**
- `GET /integration-clients`: `tokens` kini ikut dimuat di daftar, sebelumnya hanya di detail.

**Yang perlu disesuaikan di frontend**
- Integrasi PUSKOPAD: tandai token `expires_soon` di detail klien, dan klien yang punya token seperti itu di daftar.

## 0.26.0 — 2026-12-24 (password anggota massal, P1)

Password sementara untuk banyak anggota sekaligus, dan masa berlakunya. Rincian keputusan di `docs/ASUMSI.md`, bagian P1.

**Baru**
- `POST /members/issue-passwords` (admin): `{ member_ids: [1–50], reissue?: boolean }` → `data.issued[]` (`member_id`, `member_number`, `name`, `work_unit`, `temporary_password`), `data.skipped[]` (`reason` = `account_inactive`/`already_activated`/`already_issued`), dan `data.expires_at`. Password hanya dikirim sekali.
- `GET /members`: filter `account_status` = `no_password`/`temporary`/`activated`.
- `MemberResource.account`: `status` dan `temporary_password_expires_at`.
- Kode error `TEMPORARY_PASSWORD_EXPIRED` (403) di `POST /auth/login`.
- Aksi audit `member.password_issued`.

**Berubah**
- Password sementara anggota (anggota baru, reset, massal) berlaku 30 hari (`MEMBER_PASSWORD_DAYS`). Password yang sudah terbit sebelum versi ini tidak kedaluwarsa.
- Semua password sementara, termasuk akun staf, kini huruf kecil dan angka tanpa karakter yang mirip (`0/o`, `1/l/i`). Panjangnya tetap 10.

**Yang perlu disesuaikan di frontend**
- Halaman terbitkan password: pilih unit kerja, ambil anggota dengan `account_status=no_password&status=active`, kirim berurutan per 50, lalu cetak slip A4. Simpan hasil tiap permintaan di memori halaman saja, dan ingatkan admin sebelum halaman ditutup.
- Bila respons tidak diterima, anggota itu berstatus `temporary`. Tawarkan penerbitan ulang dengan `reissue: true`, sesudah konfirmasi bahwa slip lama tidak berlaku.
- Login: tampilkan pesan untuk `TEMPORARY_PASSWORD_EXPIRED`.

## 0.25.0 — 2026-12-23 (kredit belanja di laporan penjualan)

**Diperbaiki**
- `GET /reports/sales`: `by_payment_method[]` memuat `credit` (elemen terakhir), juga di tabel "Per metode bayar" Excel/PDF. Frontend: tambahkan label untuk metode `credit`.

## 0.24.0 — 2026-12-23 (kredit belanja di laporan transaksi)

**Diperbaiki**
- `GET /reports/sales/transactions`: `payments.credit` (JSON) dan kolom `kredit` (CSV, di akhir). Sebelumnya pembayaran kredit belanja tidak muncul, sehingga jumlah pembayaran bisa lebih kecil dari `total`.

## 0.23.0 — 2026-12-23 (laporan dan impor kredit belanja, KB3)

Laporan kredit belanja format PUSKOPAD, kartu angsuran, kwitansi, dan impor kredit lama. Rincian keputusan di `docs/ASUMSI.md`, bagian KB3.

**Baru**
- `GET /reports/store-credit-limits` (filter `q`, `rank_id`, `satker_id`, `with_credit`): limit, terpakai, dan sisa limit anggota aktif.
- `GET /reports/store-credit-overdue` (filter `q`): angsuran kredit menunggak, satu baris per bulan, dengan sisa keseluruhan kredit. Respons memuat `as_of` dan `cutoff`.
- `GET /reports/store-credit-customers` (filter `q`, `status` = `current`/`overdue`/`paid_off`): jumlah kredit, sisa hutang, tunggakan, dan status per anggota.
- Ketiga laporan mendukung `format=csv|xlsx|pdf`.
- `GET /store-credits/{id}/card?format=pdf|xlsx|csv`: kartu angsuran satu kredit (`format` wajib).
- `GET /store-credit-payments/{id}/receipt`: data kwitansi pembayaran angsuran (`StoreCreditPaymentReceiptResource`), termasuk sisa hutang sesudah pembayaran itu.
- `POST /imports/opening-store-credits`: impor kredit belanja yang masih berjalan di PUSKOPAD (tipe impor `opening_store_credits`, commit wajib `control_total` = total sisa pokok).
- Jenis pembayaran kredit `migration` (angsuran yang sudah terbayar di PUSKOPAD).

**Berubah**
- `StoreCreditResource`: `legacy_number`; `sale` bernilai null untuk kredit hasil impor.

**Yang perlu disesuaikan di frontend**
- Menu laporan: tiga laporan kredit baru.
- Detail kredit (admin): tombol cetak kartu angsuran, cetak kwitansi dari riwayat pembayaran, dan tampilan kredit impor tanpa penjualan (tampilkan nomor PUSKOPAD).
- Halaman impor: jenis impor kredit belanja lama.

## 0.22.0 — 2026-12-23 (kredit belanja di potong gaji, KB2)

Angsuran kredit belanja kini ikut potong gaji simpan pinjam dan bisa dibayar tunai. Rincian keputusan di `docs/ASUMSI.md`, bagian KB2.

**Baru**
- `POST /store-credits/{id}/installments/pay` (admin, wajib `Idempotency-Key`): bayar tunai angsuran tertua yang belum dibayar. Respons `StoreCreditPaymentResource` (`type`, `principal`, `service`, `amount`, `installment_numbers`, `savings_loan_posting_id`). 201 baru, 200 pengulangan.
- Status kredit `paid_off` dan filter `status=paid_off`.
- Kode error baru: `STORE_CREDIT_HAS_PAYMENTS` (void/retur penjualan yang kreditnya sudah ada pembayaran), `STORE_CREDIT_INVALID_STATUS` (bayar kredit yang tidak berjalan).
- Aksi audit: `store_credit.installment_paid`.

**Berubah**
- Daftar potongan (`deduction-list.csv` dan dokumen Excel/PDF): kolom baru `kredit_belanja` sebelum `total_potong`; `total_potong` termasuk angsuran kredit.
- `SavingsLoanPostingResource`: `deduction.credit_installment_count`, `deduction.credit_total`, `realization.credits`. `deduction.total` termasuk kredit.
- `SavingsLoanPostingItemResource`: `credit_amount`, `credits_posted`, `credit_installments[]`.
- `StoreCreditResource`: `principal_paid`, `paid_off_at`, `installments[].deduction_failure`, dan `payments[]` di detail (`GET /store-credits/{id}`, `GET /me/store-credits/{id}`).
- Void/retur penjualan berkredit ditolak (409 `STORE_CREDIT_HAS_PAYMENTS`) bila sudah ada angsuran dibayar.

**Yang perlu disesuaikan di frontend**
- Potong gaji simpan pinjam: tampilkan kolom kredit belanja di ringkasan dan per anggota (angsuran kredit beserta hasilnya).
- Detail kredit (admin): tombol "Bayar angsuran tunai", riwayat pembayaran, alasan gagal potong, status Lunas.
- Aplikasi anggota: status Lunas dan riwayat pembayaran kredit.

## 0.21.0 — 2026-12-23 (kredit belanja potong gaji, KB1)

Anggota bisa membayar belanja di kasir dengan kredit yang dicicil lewat potong gaji. Rencana lengkap di `docs/RENCANA-KREDIT-BELANJA.md`; rincian keputusan di `docs/ASUMSI.md`, bagian KB1. Pemotongan angsuran dari gaji menyusul di KB2.

**Baru**
- QR tagihan bertipe kredit: `POST /pos-bills` menerima `type` (`wallet` bawaan, atau `credit`). `credit` tidak bisa dipakai dengan `order_id`.
- `POST /me/pos-bills/{code}/authorize` menerima `tenor` (wajib untuk tagihan `credit`).
- Metode pembayaran `credit` di `POST /sales`: `{method: "credit", amount, pos_bill_id}`. `pos_bill_id` wajib dan harus tagihan `credit` yang sudah disetujui; `amount` harus sama dengan `credit_amount` tagihan. Tidak bisa dipakai untuk pesanan online. `payments` kini paling banyak 4.
- Anggota: `GET /me/store-credit` (limit, terpakai, sisa, tunggakan, pilihan tenor, persen jasa), `GET /me/store-credits` (filter `status`), `GET /me/store-credits/{id}` (dengan jadwal angsuran).
- Admin: `GET /store-credits` (filter `status`, `member_id`, `overdue`, `q`), `GET /store-credits/{id}`, `GET /members/{id}/store-credit`.
- `credit_limit` (rupiah, boleh null) di `PUT /ranks/{id}`, `POST`/`PUT /members`, serta di `RankResource` dan `MemberResource`. Perubahannya dicatat di audit log (`rank.credit_limit_changed`, `member.credit_limit_changed`).
- Kode error baru: `STORE_CREDIT_LIMIT_EXCEEDED`, `STORE_CREDIT_OVERDUE`.

**Berubah (field tambahan)**
- `PosBillResource`: `type`, `credit_amount`, `credit_tenor`. `remaining_amount` memakai `credit_amount` untuk tagihan kredit.
- `PosBillScanResource`: `type` dan `credit` (`limit`, `used`, `available`, `has_overdue`, `tenor`, `options[]`; null untuk tagihan saldo). `completed.credit_number`. Untuk tagihan kredit, `wallet_amount` dan `remaining_amount` bernilai 0.
- `SaleResource`: `store_credit` (`id`, `number`, `tenor`, `status`) dan `reversal.credit_cancelled`. `SaleReceiptResource`: `store_credit` dengan jadwal angsuran.
- Void/retur penjualan berkredit membatalkan kreditnya (`status: cancelled`) tanpa uang keluar.
- Ringkasan shift: `payments.credit`.
- Laporan rekap belanja anggota dan rekap bulanan: kolom `credit` kini terisi (sebelumnya selalu 0). Riwayat transaksi menampilkan "Kredit" sebagai cara bayar.

**Perbaikan**
- Rekap belanja anggota tidak lagi gagal (500) bila ada barang yang dijual di bawah harga beli. Jasa untuk barang itu kini dihitung negatif.

**Yang perlu disesuaikan di frontend**
- Kasir: pilihan "Kredit" yang membuat QR tagihan `type: credit`. Setelah anggota menyetujui, kirim pembayaran `credit` dengan `pos_bill_id`. Tampilkan jadwal angsuran di struk.
- Aplikasi anggota: layar persetujuan QR tagihan kredit (limit, pilihan tenor dengan rinciannya, PIN), serta halaman "Kredit belanja" (limit dan daftar kredit dengan jadwal angsuran).
- Admin: field batas kredit di form pangkat dan anggota, kartu limit kredit di detail anggota, dan halaman daftar kredit belanja.

## 0.20.0 — 2026-12-22 (klien integrasi bridging, B1)

Endpoint admin untuk mengelola klien API bridging PUSKOPAD. API bridging sendiri punya kontrak terpisah: `docs/bridging-openapi.json` dan `docs/CHANGELOG-BRIDGING.md`. Tidak ada endpoint lama yang berubah. Rincian keputusan di `docs/ASUMSI.md`, bagian B1.

**Baru** (hanya admin; perubahan tercatat di audit log)
- `GET /integration-clients`, `POST /integration-clients` `{name, environment_note?, allowed_ips[]}`.
- `GET /integration-clients/{id}`: termasuk `tokens[]` (`{id, name, scopes, last_used_at, expires_at, created_at}`), tanpa teks token.
- `PATCH /integration-clients/{id}` `{name?, environment_note?, allowed_ips?, status?}`. `status: revoked` menghapus semua token klien.
- `POST /integration-clients/{id}/tokens` `{name, scopes[], expires_in_days?}`: teks token hanya dikirim sekali di `meta.token`.
- `DELETE /integration-clients/{id}/tokens/{tokenId}`.
- `GET /integration-access-logs`: log akses API bridging. Filter `integration_client_id`, `unauthenticated`, `status`, `path`, `from`/`to`; mendukung `format=csv|xlsx|pdf`.
- Aksi audit: `integration_client.created`, `integration_client.updated`, `integration_token.issued`, `integration_token.revoked`.
- Kode error baru (dipakai API bridging): `INTEGRATION_UNAUTHENTICATED`, `INTEGRATION_FORBIDDEN_IP`, `INTEGRATION_SCOPE_MISSING`, `INTEGRATION_DISABLED`.

**Yang perlu disesuaikan di frontend**
- Layar "Integrasi PUSKOPAD" (admin), berisi:
  - daftar klien;
  - form klien (nama, catatan, daftar IP/CIDR);
  - tombol cabut klien;
  - daftar token dengan tombol buat dan cabut. Teks token tampil sekali, dengan tombol salin dan peringatan bahwa token tidak bisa dilihat lagi;
  - tabel log akses dengan filter.
## 0.19.0 — 2026-12-22 (berkas format USIPA, E3)

Tiga unduhan baru untuk diunggah ke fitur Import USIPA. Susunan kolomnya sama persis dengan template resmi USIPA. Tidak ada endpoint lama yang berubah. Rincian keputusan di `docs/ASUMSI.md`, bagian E3.

**Baru** (hanya admin; setiap unduhan tercatat di audit log)
- `GET /exports/usipa/members?since=YYYY-MM-DD`: CSV anggota baru (kolom template Import Anggota). Tanpa `since`, berisi anggota yang dibuat sejak unduhan terakhir. Hanya `format=csv`, karena USIPA tidak menerima `.xlsx` untuk anggota.
- `GET /exports/usipa/savings?period=YYYY-MM&format=xlsx|csv`: setoran simpanan pokok/wajib/sukarela per anggota pada periode itu (**bukan saldo**). Bawaan `xlsx`.
- `GET /exports/usipa/loans?period=YYYY-MM`: Excel dua sheet ("Input Pinjaman & Angsuran" dan "Data Anggota") berisi pinjaman yang dicairkan pada periode itu.
- Aksi audit baru: `usipa_export.members`, `usipa_export.savings`, `usipa_export.loans`.

**Yang perlu disesuaikan di frontend**
- Halaman baru "Berkas USIPA" (admin) dengan tiga tombol unduh:
  - anggota baru, dengan tanggal `since` opsional;
  - simpanan, dengan pilihan periode dan format;
  - pinjaman, dengan pilihan periode.
- Tampilkan catatan bahwa berkas simpanan berisi setoran periode, dan saat impor di USIPA admin harus memilih metode Kas/Bank.
## 0.18.0 — 2026-12-21 (data anggota USIPA, U1)

NRP/NIP/No Anggota USIPA kini menjadi nomor anggota (`member_number`) sekaligus username login anggota. Nomor `SPR-xxxx` otomatis tidak dibuat lagi. Ada master pangkat dan satker, status keanggotaan USIPA, dan ID Pelanggan USIPA. Rincian keputusan di `docs/ASUMSI.md`, bagian U1.

**Berubah (perlu disesuaikan)**
- `POST /members`: `member_number` **wajib** (1–18 angka, unik; juga tidak boleh sama dengan username lain). Server tidak lagi membuat nomor otomatis.
- `PATCH /members/{member}`: `member_number` boleh diubah (koreksi NRP). Username login ikut berubah, dan perubahannya tercatat di audit log (`member.number_changed`).
- `POST /imports/members`: kolom `no_anggota` (NRP) kini **wajib**, berisi 1–18 angka.
- `POST /auth/login`: anggota login dengan NRP sebagai `username`.
- `POST /users`: username staf yang seluruhnya angka ditolak, karena dicadangkan untuk NRP. Aturan awalan `SPR-` dihapus.
- `GET /reports/member-purchases`: `member.nrp` berisi NRP (= `member_number`) dan `member.rank` berisi nama pangkat (null bila belum diisi). Kolom Pangkat di Excel/PDF terisi.

**Baru**
- `GET/POST /ranks`, `PATCH /ranks/{rank}`: master pangkat `{id, name, sort_order, deduction_amount, is_active}`. Bawaan urut `sort_order` (urutan dropdown USIPA). `deduction_amount` = nominal potongan per pangkat (rupiah) atau null. Ubah hanya untuk admin; kasir boleh membaca.
- `GET/POST /satkers`, `PATCH /satkers/{satker}`: master satker `{id, name, is_active}`, dengan pola yang sama seperti unit kerja.
- `POST /members/{member}/membership-status` `{membership_status, reason}`: mengubah status keanggotaan (`active`/`mutation`/`retired`/`deceased`) dan mencatatnya di audit log. `deceased` sekaligus menonaktifkan akun; status lain tidak mengubah akun.
- `MemberResource`: `usipa_customer_id`, `rank` (`RankResource` atau null), `satker` (`{id, name, is_active}` atau null), `membership_status`.
- `POST /members` dan `PATCH /members/{member}`: field opsional `usipa_customer_id` (unik), `rank_id`, `satker_id` (harus aktif).
- `GET /members`: filter `membership_status`, `rank_id`, `satker_id`. Pencarian `q` mencocokkan awal NRP.
- `GET /reports/member-purchases`: filter `rank_id`, `satker_id`.
- `POST /imports/members`: kolom opsional `id_pelanggan_usipa`, `pangkat`, `satker` (dicocokkan ke master tanpa membedakan huruf besar/kecil), dan `status_keanggotaan` (`aktif`/`mutasi`/`pensiun`/`meninggal dunia`).
- Kode error `MEMBER_DECEASED` (422): `POST /members/{member}/activate` untuk anggota berstatus Meninggal Dunia.

**Yang perlu disesuaikan di frontend**
- Form tambah anggota: isian NRP wajib; tambahkan pilihan pangkat dan satker serta isian ID Pelanggan USIPA.
- Detail anggota: tampilkan pangkat, satker, ID USIPA, dan status keanggotaan, beserta tindakan ubah status keanggotaan (dengan alasan).
- Halaman login anggota: label "NRP" menggantikan "nomor anggota".
- Layar master data: Pangkat dan Satker.
- Templat impor anggota: `no_anggota` wajib berisi NRP, ditambah empat kolom baru.

## 0.17.0 — 2026-12-21 (laporan toko format PUSKOPAD, E2)

Kolom Excel/PDF laporan toko kini sama dengan laporan PUSKOPAD. Ada empat endpoint baru dan beberapa field JSON tambahan. Tidak ada field yang dihapus. Rincian keputusan di `docs/ASUMSI.md`, bagian E2.

**Baru**
- `GET /reports/member-purchases`: Rekapitulasi Belanja Anggota. Filter rentang (`range`/`from`/`to`), `q`, `work_unit_id`, `format`. Isi `data[]`: `member{id, member_number, name, nrp, rank}`, `transactions`, `cash`, `credit`, `coupon`, `wallet`, `transfer` (QRIS), `total`, `service`. Ditambah `totals`, `range`, dan `meta`.
- `GET /reports/monthly?period=YYYY-MM`: Rekapitulasi Bulanan Toko. Isi `data`: `period`, `transactions`, `sales{total, cash, credit, coupon, wallet, transfer}`, `cost`, `quantity`, `purchases{count, total}`, `service`.
- `GET /reports/stocktakes`: Riwayat Stok Opname, satu baris per barang dari opname yang dikonfirmasi. Filter rentang tanggal konfirmasi, `stocktake_id`, `has_difference`, `format`.
- `GET /stocktakes/{stocktake}/worksheet`: lembar kerja Daftar Stok Opname. Berisi semua produk aktif dengan `opening`, `purchased`, `sold`, dan `system_quantity`. Filter `category_id`, `format`.
- `GET /purchases?format=csv|xlsx|pdf`: Laporan Riwayat Belanja Barang. Unduhan tanpa `status` hanya memuat faktur aktif.
- Field JSON tambahan:
  - `GET /reports/stock`: `data[].barcodes`, `data[].selling_price`;
  - `GET /reports/sales/products`: `data[].barcodes`, `data[].category`, `data[].unit`;
  - `StocktakeItemResource`: `unit_cost`, `unit_price` (HPP/HPJ saat hitungan diisi).

**Berubah (berkas unduhan)**
- Judul dan nama berkas:
  - "Laporan Stok dan Nilai Persediaan" → "Daftar Persediaan Barang Toko Primer";
  - "Laporan Produk Terlaris" → "Laporan Barang Terjual";
  - "Laporan Transaksi Penjualan" → "Laporan Riwayat Transaksi Penjualan".
- Excel/PDF Riwayat Transaksi kini 7 kolom, A4 tegak, dengan tanda tangan Petugas/Kasir dan "Mengetahui, Pengurus Koperasi".
- Excel/PDF Stok dan Barang Terjual memakai kolom PUSKOPAD: Kode, Barcode, HPP, HPJ, Nominal HPP / Total Jasa.
- CSV: nama berkas dan urutan kolom lama tidak berubah. Kolom baru ditambahkan di akhir:
  - stok: `barcode`, `harga_jual`;
  - produk: `barcode`, `kategori`, `satuan`;
  - transaksi: `pelanggan`, `pembayaran`.
- Route `GET /purchases` kini memakai batas laju `documents`, sama seperti daftar lain yang bisa diunduh.

**Yang perlu disesuaikan di frontend**
- Tambah tombol unduh untuk Riwayat Belanja (`/purchases`), Lembar Kerja Opname, Riwayat Opname, Rekap Belanja Anggota, dan Rekap Bulanan.
- Perbarui teks yang menyebut judul laporan lama.

## 0.16.1 — 2026-12-21 (gaya laporan PUSKOPAD, E1)

Skema JSON dan `openapi.json` tidak berubah. Yang berubah hanya tata letak berkas `format=xlsx|pdf`; CSV tetap sama.

**Berubah**
- Excel dan PDF semua laporan memakai gaya PUSKOPAD: kop, judul huruf besar, kolom No, "TOTAL KESELURUHAN", dan tanda tangan "Kalak Toko" (laporan toko) atau "Pengurus Koperasi" (laporan lain). Rincian di `docs/ASUMSI.md`, bagian E1.
- Excel: sheet "Ringkasan" dihapus; ringkasan ada di atas tabel pada sheet pertama. Setiap sheet diawali kolom No, sehingga kolom data bergeser satu ke kanan.
- `.env` baru: `STORE_EMAIL`, `EXPORT_LOGO_PATH`, `EXPORT_APPROVER_TITLE`. Bawaan `EXPORT_SIGNER_TITLE` menjadi "Kalak Toko".

**Yang perlu disesuaikan di frontend**
- Tidak ada perubahan pemanggilan. Bila ada pratinjau atau panduan yang menyebut sheet "Ringkasan", perbarui teksnya.
## 0.16.0 — 2026-12-21 (pinjaman tanpa syarat simpanan, AR-18)

Keputusan pengurus 2026-12-21: semua anggota aktif boleh mengajukan pinjaman, termasuk anggota baru yang simpanannya Rp 50.000 atau Rp 0. Pengurus menilai kelayakan saat meninjau pengajuan.

**Ditambahkan**
- `GET /loan-rules` → `data.loan.plafon_base` (integer, rupiah): plafon setiap anggota aktif berapa pun simpanannya. Diatur lewat `LOAN_PLAFON_BASE` (bawaan Rp 500.000) dan tidak pernah kurang dari `min_amount`.

**Berubah arti (bentuk respons sama)**
- `plafon` di `SavingsAccountResource` (`GET /me/savings`, `GET /members/{member}/savings`, `GET /savings`), dan kolom `plafon` di ekspor `GET /savings?format=csv|xlsx|pdf`:
  - Sebelumnya: min(`plafon_max`, total simpanan × `plafon_multiplier` dibulatkan ke bawah ke `plafon_rounding`). Anggota bersimpanan kecil bisa mendapat plafon 0.
  - Sekarang: min(`plafon_max`, max(`plafon_base`, total simpanan × `plafon_multiplier` dibulatkan ke bawah ke `plafon_rounding`)). Plafon tidak pernah di bawah `plafon_base`.
  - Contoh dengan aturan bawaan: simpanan Rp 0 atau Rp 50.000 → Rp 500.000; Rp 80.000 → Rp 500.000 (dulu Rp 400.000); Rp 1.000.000 → Rp 5.000.000 (tidak berubah).
- `loan_eligibility` (`GET /me/savings`, `GET /members/{member}/savings`) tidak lagi menolak karena simpanan. Alasan "Total simpanan belum mencukupi untuk mengajukan pinjaman." dihapus.
  - `eligible: false` (`LOAN_NOT_ELIGIBLE`) kini hanya untuk anggota nonaktif, atau anggota yang masih punya pengajuan menunggu atau pinjaman berjalan.
- `POST /me/loans`: `LOAN_NOT_ELIGIBLE` tidak lagi terjadi karena simpanan. Pemeriksaan lain tetap: nominal antara `min_amount` dan `plafon` anggota (`VALIDATION_FAILED` pada `amount`), tenor harus termasuk `tenors`, dan nominal harus bisa dibagi ke tenor.

**Yang perlu disesuaikan di frontend**
- Teks plafon dan kelayakan di aplikasi anggota. Pesan "simpanan belum mencukupi" tidak akan muncul lagi; rumus plafon bisa ditampilkan dari `plafon_base`, `plafon_multiplier`, dan `plafon_max`.
- Peringatan "melebihi plafon" di dialog tinjau admin: bandingkan dengan `plafon` dari API, jangan menghitung ulang dari simpanan.
- Kolom plafon di daftar simpanan, dan data mock (anggota bersimpanan kecil kini berplafon `plafon_base`).

## 0.15.1 — 2026-12-19 (perkiraan angsuran pengajuan, AR-16)

Diubah nilainya (tidak memutus kontrak; bentuk respons sama).

- `monthly_installment` di `LoanResource` (`GET /loans`, `/loans/{loan}`, `/me/loans`, `/me/loans/{loan}`, dan respons ajukan/setujui/tolak) kini terisi untuk pinjaman `submitted` dan `rejected`. Sebelumnya 0.
  - Nilainya perkiraan angsuran pertama bila disetujui: pokok angsuran pertama (dibulatkan ke atas seperti jadwal) + bunga flat dari `interest_rate_bp` yang disalin saat pengajuan. Sama dengan `monthly` di `GET /loan-simulation` pada saat pengajuan.
  - Untuk pinjaman berjalan dan lunas tetap angsuran pertama dari jadwal.
  - Perkiraan bisa berbeda dari jadwal hanya bila aturan pembulatan pokok diubah sebelum pinjaman disetujui.
- Kolom `angsuran_per_bulan` di unduhan `GET /loans?format=csv|xlsx|pdf` memakai nilai yang sama.
- FE boleh berhenti menghitung angsuran pengajuan dari simulasi.

## 0.15.0 — 2026-12-18 (unduhan Excel dan PDF)

Ditambahkan (tidak memutus kontrak). CSV yang sudah ada tidak berubah: kolom, nilai, dan nama berkasnya sama.

**`format` kini `json|csv|xlsx|pdf`** di semua endpoint yang sebelumnya menerima `format=csv`:
- Laporan: `GET /reports/sales`, `/reports/sales/products`, `/reports/sales/transactions`, `/reports/stock`, `/reports/wallets`.
- Daftar: `GET /orders`, `/shifts`, `/audit-logs`, `/salary-topups`, `/products/{product}/stock-movements`, `/members/{member}/wallet/transactions`, `/me/wallet/transactions`.
- `xlsx` mengembalikan `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`; `pdf` mengembalikan `application/pdf`.
- Nama berkas Excel/PDF mudah dibaca, mis. `Laporan Penjualan 2026-12-01 sd 2026-12-18.xlsx`. Nama berkas CSV tetap seperti sebelumnya.
- Laporan penjualan Excel/PDF memuat ringkasan, per hari, per metode bayar, dan per kasir. CSV-nya tetap per hari.

**Ekspor baru simpan pinjam** (`format=json|csv|xlsx|pdf`):
- `GET /savings` (simpanan per anggota dengan total dan plafon).
- `GET /loans` (pinjaman dengan sisa pokok dan tunggakan, mengikuti filter daftar). Sisa pokok hanya terisi untuk pinjaman berjalan; selain itu 0.
- `GET /members/{member}/savings/transactions` (mutasi simpanan).
- `GET /savings-loans/summary` (ringkasan simpan pinjam).

**Rute baru** dengan `format` wajib `csv|xlsx|pdf`:
- `GET /savings-loan-postings/{savingsLoanPosting}/deduction-list`: daftar potongan.
- `GET /savings-loan-postings/{savingsLoanPosting}/follow-up`: realisasi perlu tindak lanjut.
- Rute `.csv` yang lama tetap ada.

**Batas baris**
- Excel dan CSV: 50.000 baris.
- PDF: 1.000 baris (`EXPORT_PDF_MAX_ROWS`).
- Di atas batas, API membalas 422 `VALIDATION_FAILED` dengan pesan yang menyarankan Excel atau mempersempit filter.
- Unduhan `xlsx` dan `pdf` dibatasi 10 per menit per pengguna di semua endpoint di atas; di atas itu API membalas 429. JSON dan CSV tidak terkena batas ini.

**Konfigurasi baru (opsional)**
- `EXPORT_PDF_MAX_ROWS`.
- `EXPORT_CITY`: kota di atas tanda tangan PDF.
- `EXPORT_SIGNER_TITLE`: default "Ketua Koperasi".
- `EXPORT_SIGNER_NAME`: kosong = garis tanda tangan tanpa nama.

## 0.14.2 — 2026-12-18 (perbaikan bug)

Bentuk kontrak tidak berubah; hanya perilaku API yang diperbaiki. Menjawab permintaan frontend AR-17.

**Tanggal bergabung anggota (AR-17)**
- Berlaku untuk `joined_at` di `POST /members` dan `PATCH /members/{member}`, serta `tanggal_bergabung` di `POST /imports/members`.
- Batas "paling lambat hari ini" kini dihitung dengan tanggal WIB, sama seperti `purchased_on` dan tanggal di impor lain. Sebelumnya dihitung dengan UTC, sehingga antara pukul 00.00 dan 07.00 WIB tanggal hari itu ditolak.
- Pesan error kini menyebut tanggalnya, misalnya "Tanggal bergabung tidak boleh melewati 2026-12-18.", bukan "melewati today".

## 0.14.1 — 2026-12-17 (perbaikan bug)

Bentuk kontrak tidak berubah; hanya perilaku API yang diperbaiki. Menjawab permintaan frontend AR-14 dan AR-15.

**Parameter query boolean (AR-14)**
- Semua 21 parameter query bertipe `boolean` kini menerima `true`/`false`, sesuai serialisasi query OpenAPI. Huruf besar/kecil tidak berpengaruh.
- Sebelumnya hanya `1`/`0` yang diterima, dan `?active=true` dibalas 422 `VALIDATION_FAILED`.
- `1`/`0` tetap diterima. Nilai lain, misalnya `yes`, tetap 422.

**Dashboard (AR-15)**
- `GET /reports/dashboard` tidak lagi membalas 500 saat ada produk aktif dengan stok di bawah stok minimum.
- Daftar `low_stock.items` tetap diurutkan dari selisih stok terhadap minimum yang paling kecil.

## 0.14.0 — 2026-12-16 (profil anggota dan total bunga)

Ditambahkan (tidak memutus kontrak). Menjawab permintaan frontend AR-09 dan AR-13.

**Profil anggota (AR-09)**
- `UserResource.member` (`GET /me`, `POST /auth/login`, `POST /auth/change-password`): field baru `phone` (`string|null`) dan `joined_at` (Y-m-d).

**Pinjaman (AR-13)**
- `LoanResource.total_interest` (integer): total bunga sepanjang tenor.
  - Dari jadwal angsuran bila sudah ada (pinjaman berjalan, lunas, atau migrasi).
  - Pengajuan dan pinjaman ditolak: bunga per bulan × tenor dengan bunga yang disalin saat pengajuan. Angkanya sama dengan `total_interest` di `GET /loan-simulation` saat diajukan, dan tidak berubah setelah disetujui.

## 0.13.1 — 2026-12-15 (perbaikan tipe di kontrak)

Hanya `openapi.json` yang berubah; JSON yang dikirim API tidak berubah. Menjawab permintaan frontend AR-08, AR-10, AR-11, dan AR-12. Setelah menyalin berkas ini, frontend bisa menghapus cast dan penanganan dua bentuk untuk field di bawah.

**Unggah top-up potong gaji (AR-08)**
- `POST /salary-topups` → `period`: kini `string` dengan `pattern: ^\d{4}-\d{2}$`, tanpa `enum`. Nilainya tetap harus salah satu dari `GET /salary-topups/periods`; bila tidak, 422 `VALIDATION_FAILED` di `period` seperti sebelumnya.
- Sebelumnya `enum` berisi empat bulan yang berlaku saat dokumen dibuat, sehingga kontrak kedaluwarsa setiap bulan.

**Audit log (AR-10)**
- `GET /audit-logs/actions` → `data`: larik `string`.

**Simulasi pinjaman (AR-11)**
- `GET /loan-simulation` → `data`: skema baru `LoanSimulationResource` dengan `principal`, `interest`, `monthly`, `last_principal`, `total_interest`, `total_payment`, `admin_fee`, `net_disbursed` (semua `integer`, wajib).

**Simpan pinjam (AR-12)**
- `SavingsAccountResource.plafon` → `integer`; `loan_eligibility.eligible` → `boolean`.
- `LoanResource.remaining_total`, `overdue_amount` → `integer`; `next_installment.number`, `next_installment.amount` → `integer`.
- `LoanPaymentResource.installment_numbers` → larik `integer`.
- `GET /savings-loan-postings/next` → `open_posting`: `SavingsLoanPostingResource` atau `null`.

## 0.13.0 — 2026-12-15 (data tambahan untuk layar frontend)

Ditambahkan (tidak memutus kontrak): field dan parameter baru, field lama tidak berubah.

**QR tagihan di aplikasi anggota (AR-04)**
- `PosBillScanResource` (`GET /me/pos-bills/{code}`, `POST .../authorize`): field baru `completed {sale_number, sale_total, wallet_amount, balance_after}`. Terisi setelah status `completed`; null sebelumnya. Bentuknya sama dengan `used` pada kode bayar (`PayTokenResource`).

**Pinjaman**
- `LoanResource.first_installment_period` (YYYY-MM | null):
  - pengajuan `submitted`: periode yang dipakai bila disetujui sekarang (bulan berikutnya bila daftar potongan bulan berjalan sudah dibuat);
  - pinjaman `active`/`paid_off`: periode angsuran ke-1;
  - pinjaman `rejected`: null.
- `GET /loans`:
  - filter `decided_from` (Y-m-d, zona waktu toko): disetujui/ditolak sejak tanggal itu;
  - `sort` bertambah `decided_at` dan `overdue_amount` (`-overdue_amount` = tunggakan terbanyak dulu).

**Simpanan**
- `SavingsTransactionResource.number`: nomor bukti setoran sukarela tunai, `SKR-YYYYMMDD-NNNN` (urutan harian, zona waktu toko). Null untuk mutasi lain, termasuk setoran sebelum versi ini.
- `SavingsTransactionResource.period`: periode potong gaji (YYYY-MM) untuk simpanan wajib hasil posting; null untuk mutasi lain.

**Tidak dikerjakan di backend**
- AR-05: tidak ada CSV per kasir dan per metode bayar. Frontend memilih opsi (a): tombol unduh keduanya dihapus, dan rinciannya hanya ditampilkan di layar dari JSON `GET /reports/sales` (`by_channel.cashiers`, `by_payment_method`). `GET /reports/sales?format=csv` tetap berisi rincian per hari.

## 0.12.1 — 2026-12-12 (perbaikan dokumen kontrak)

Hanya `openapi.json` yang berubah; respons API tidak berubah. Menjawab permintaan frontend AR-01, AR-02, dan AR-03. Setelah menyalin berkas ini, frontend bisa menghapus penyesuai di `src/api/compat.ts` dan memakai tipe hasil generate.

**Versi (AR-02)**
- `info.version` kini berisi versi kontrak (`0.12.1`) dan diperiksa test agar sama dengan entri teratas berkas ini.

**Respons yang sebelumnya bertipe `string` (AR-01)**
- 8 endpoint ber-`Idempotency-Key` kini mendokumentasikan `201` (baru dibuat) dan `200` (pengulangan) dengan skema `{data: ...Resource}`:
  - `POST /sales`, `POST /qris-payments`, `POST /me/orders`, `POST /me/loans`;
  - `POST /members/{member}/wallet/adjustments`, `POST /members/{member}/savings/sukarela`;
  - `POST /loans/{loan}/installments/pay`, `POST /loans/{loan}/payoff`.

**Larik yang kini bertipe isi (AR-01)**
- `SaleResource.items[]`, `payments[]`.
- `SaleReceiptResource.items[]`, `payments[]`.
- `SalePreviewResource.items[]`, `OrderPreviewResource.items[]`, `PurchaseResource.items[]`.
- `HeldCartResource.items[]` (dengan `product` atau null), dan `GET /held-carts` → `data[]` berisi `HeldCartResource`.
- `LoanResource.installments[]`, `SavingsLoanPostingItemResource.installments[]`.
- `GET /reports/dashboard`: `low_stock.items[]`, `chart_7d[]`, `chart_30d[]`, `recent_sales[]`.
- `GET /reports/sales`: `by_day[]`, `by_payment_method[]`, `by_channel.cashiers[]`.
- `data[]` di `GET /reports/sales/products`, `/reports/sales/transactions`, `/reports/stock`, `/reports/wallets`.
- `GET /salary-topups/periods` → `data[]`.
- `GET /loan-rules` → `loan.tenors[]` (integer).

**Objek yang kini berproperti (AR-01)**
- `GET /wallets/reconciliation` → `data`.
- `GET /loans/{loan}/payoff-quote` → `data`.

**Tipe yang diperbaiki (AR-01)**
- `MasterDataResource.id` → `integer`, `is_active` → `boolean`.
- `ProductResource.photo_url`, `CatalogProductResource.photo_url` → `string|null`.
- `OrderPreviewResource.total` → `integer`.
- `PosBillScanResource.wallet_amount`, `remaining_amount` → `integer`.
- `SaleReceiptResource.wallet_balance_after` → `integer|null`.

**Header (AR-03)**
- `Idempotency-Key` dideklarasikan sebagai parameter header wajib di 12 endpoint yang mewajibkannya. Yang belum disebut di atas: `POST /sales/{sale}/void`, `POST /sales/{sale}/return`, `POST /salary-topups/{id}/confirm`, `POST /savings-loan-postings/{id}/post`.
- Header respons `Idempotent-Replayed` (`true`/`false`) dideklarasikan di respons sukses endpoint tersebut.
- Header respons `X-Request-Id` dideklarasikan di semua respons (`components.headers`).

## 0.12.0 — 2026-12-12 (M9b: potong gaji simpan pinjam)

Ditambahkan (tidak memutus kontrak). Semua endpoint baru hanya untuk admin.

**Potong gaji simpan pinjam**
- `GET /savings-loan-postings/next`: `period`, `period_name`, `current_period`, `can_create`, `last_posted_period`, `open_posting` (daftar yang sedang diproses, atau null).
- `GET /savings-loan-postings`: riwayat; filter `period`, `status` (`draft`, `reconciled`, `posted`, `cancelled`).
- `POST /savings-loan-postings` `{period}`: menyimpan daftar potongan periode berikutnya dan membatalkan daftar lama periode itu yang belum diposting. Error `PERIOD_NOT_OPEN` (422), `PERIOD_ALREADY_POSTED` (409).
- `GET /savings-loan-postings/{id}`: `deduction {member_count, installment_count, wajib_total, installment_total, total}` dan `realization {total_deducted, wajib, installments, unallocated, failed_member_count, issue_count, ...}` (null sebelum diunggah).
- `GET .../{id}/items`: per anggota, termasuk `status`, `deducted`, `note`, `unallocated`, dan `installments[]` dengan `outcome` (`paid`, `failed`, `skipped`) serta `failure_reason`. Filter `status`, `has_installments`, `q`; urutan `member_number`, `total_amount`.
- `GET .../{id}/issues`: baris berkas yang tidak cocok (`unknown_member`, `duplicate`, `period_mismatch`, `invalid_amount`).
- `GET .../{id}/deduction-list.csv` (`periode, no_anggota, nama, unit_kerja, simpanan_wajib, angsuran, total_potong`) dan `GET .../{id}/follow-up.csv`.
- `POST .../{id}/realization` (multipart `file`): kolom `periode, no_anggota, terpotong`, opsional `nama, total_potong, keterangan`. Unggah ulang menggantikan hasil sebelumnya.
- `POST .../{id}/post` `{control_total}`:
  - wajib `Idempotency-Key`;
  - error `RECONCILIATION_MISMATCH`, `VALIDATION_FAILED` (realisasi belum diunggah), `PERIOD_ALREADY_POSTED`, `PERIOD_NOT_OPEN`, `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED`, `IMPORT_STALE`, `IDEMPOTENCY_KEY_REUSED`.
- `POST .../{id}/cancel`: hanya untuk daftar yang belum diposting.
- Kode error baru: `PERIOD_ALREADY_POSTED`, `PERIOD_NOT_OPEN`.

**Perilaku yang berubah**
- **Tunggakan** kini juga mencakup angsuran belum dibayar di periode yang sudah diposting (gagal potong), walaupun periodenya bulan berjalan. Ini berlaku untuk `overdue_count`, `overdue_amount`, `installments[].is_overdue`, filter `GET /loans?overdue=`, ringkasan, dan `payoff-quote`.
- **Pinjaman yang disetujui** setelah daftar potongan bulan berjalan dibuat mulai diangsur bulan berikutnya.
- `loan_payments.type` bertambah `payroll_deduction`.

**Ditambahkan pada respons yang ada**
- `installments[]` di `GET /loans/{loan}` dan `GET /me/loans/{loan}`:
  - `paid_via`: `payroll`, `cash`, `payoff`, `migration`, atau null;
  - `deduction_failure`: alasan gagal potong.
- `GET /savings-loans/summary`: `posting {last_posted_period, next_period, current_posted}`.

**Catatan untuk frontend**
- Langkah tab "Potong gaji" sama dengan prototype. Perhitungan rekonsiliasi kini dilakukan di server; frontend menampilkan `items`, `issues`, dan angka `realization`.
- Langkah 4 meminta total kontrol dari bagian keuangan, lalu mengirimnya sebagai `control_total`.

## 0.11.0 — 2026-12-11 (M9a: simpanan dan pinjaman)

Ditambahkan (tidak memutus kontrak). Simpan pinjam terpisah dari saldo belanja; persen dalam basis poin (`100` = 1%).

**Aturan (semua pengguna yang masuk)**
- `GET /loan-rules`: simpanan pokok, simpanan wajib per bulan, bunga, biaya admin, tenor, minimum, dan parameter plafon serta pelunasan.
- `GET /loan-simulation?amount=&tenor=`: `principal`, `interest`, `monthly`, `last_principal`, `total_interest`, `total_payment`, `admin_fee`, `net_disbursed`. Bila pembulatan tidak memungkinkan: 422 dengan error di `amount`.

**Aplikasi anggota**
- `GET /me/savings`: `balances {pokok, wajib, sukarela}`, `total`, `plafon`, `loan_eligibility {eligible, code, reason}`.
- `GET /me/savings/transactions`: filter `kind` dan `type`, berpaginasi.
- `GET /me/loans`: filter `status`, boleh beberapa dipisah koma. `GET /me/loans/{loan}` memuat `installments` dan `payments`.
- `POST /me/loans` `{amount, tenor, purpose}`:
  - wajib `Idempotency-Key`; pengulangan mengembalikan 200;
  - error `LOAN_NOT_ELIGIBLE`, `VALIDATION_FAILED` (`amount` di luar minimum–plafon, `tenor` tidak tersedia), `IDEMPOTENCY_KEY_REUSED`;
  - dibatasi 10 permintaan/menit.

**Admin**
- `GET /savings-loans/summary`: total simpanan per jenis; jumlah pinjaman berjalan, sisa pokok, tagihan periode berjalan, tunggakan, dan pengajuan menunggu.
- `GET /savings`: daftar simpanan per anggota dengan plafon; filter `q`, `status`.
- `GET /members/{member}/savings` (dengan `loan_eligibility`) dan `GET /members/{member}/savings/transactions` (dengan `is_reversed`).
- `POST /members/{member}/savings/sukarela` `{amount, note?}`: setoran sukarela tunai; wajib `Idempotency-Key`.
- `POST /savings-transactions/{id}/reverse` `{reason}`: koreksi setoran/saldo awal yang salah catat. Error `SAVINGS_ALREADY_REVERSED`, `SAVINGS_INSUFFICIENT` (409).
- `GET /loans`: filter `status` (boleh beberapa), `overdue`, `member_id`, dan `q` (nomor pinjaman, nama, atau nomor anggota). `GET /loans/{loan}` memuat `installments` dan `payments`.
- `POST /loans/{loan}/approve` `{disbursement_method: transfer|cash, disbursement_reference?}` dan `POST /loans/{loan}/reject` `{reason}`. Error `LOAN_INVALID_STATUS` (409), `MEMBER_INACTIVE` (403).
- `POST /loans/{loan}/installments/pay`: angsuran tertua dibayar tunai; wajib `Idempotency-Key`.
- `GET /loans/{loan}/payoff-quote` → `{principal, interest, total, waived_interest, installment_count}`. `POST /loans/{loan}/payoff` `{amount}` mengharuskan `amount` = `total` saat ini (bila tidak: `PAYMENT_TOTAL_MISMATCH`, 409); wajib `Idempotency-Key`.
- Impor (alur pratinjau → commit yang sama):
  - `POST /imports/opening-savings`: kolom `no_anggota, pokok, wajib, sukarela, tanggal_cutoff`;
  - `POST /imports/opening-loans`: kolom `no_anggota, nominal, tenor, bunga_persen, periode_angsuran_pertama, angsuran_terbayar, sisa_pokok, tanggal_cair`, opsional `no_pinjaman_lama, keperluan`;
  - commit keduanya wajib `control_total` (total simpanan, atau total sisa pokok);
  - `ImportType` bertambah `opening_savings` dan `opening_loans`.
- Kode error baru: `LOAN_NOT_ELIGIBLE`, `LOAN_INVALID_STATUS`, `SAVINGS_ALREADY_REVERSED`, `SAVINGS_INSUFFICIENT`.

**Perilaku yang berubah**
- `POST /members` sekarang juga mencatat simpanan pokok pendaftaran (`SAVINGS_PRINCIPAL_AMOUNT`, bawaan Rp 100.000; 0 = tidak dicatat). Respons tidak berubah.

**Catatan untuk frontend**
- Tidak ada penarikan simpanan; tombol "Tarik" perlu dihapus.
- Status pinjaman: `submitted`/`active`/`paid_off`/`rejected` (frontend: `diajukan`/`aktif`/`lunas`/`ditolak`).
- Posting potong gaji simpan pinjam (tab "Posting") menyusul di M9b.

## 0.10.0 — 2026-12-11 (kebutuhan layar prototype)

Ditambahkan (tidak memutus kontrak):
- `GET /catalog/products/{product}`: detail produk katalog, bentuk sama dengan item daftar. 404 `NOT_FOUND` bila produk tidak aktif atau tidak dijual online.
- Produk katalog (daftar dan detail) mendapat `is_low_stock`: `true` bila `stock_available` > 0 dan ≤ stok minimum produk. Stok fisik dan stok minimum tetap tidak ditampilkan.
- `GET /sales`: setiap baris memuat `member` (atau null), `items`, dan `payments`, dengan bentuk sama seperti `GET /sales/{sale}`.
- `GET /orders` dan `GET /me/orders`:
  - setiap baris memuat `items`;
  - filter `active`: `true` = `pending_payment` yang belum lewat batas, `paid`, `preparing`, `ready_for_pickup`; `false` = `completed`, `cancelled`, `expired` (termasuk `pending_payment` yang sudah lewat batas);
  - filter `member_id` khusus `GET /orders` (staf); diabaikan di `GET /me/orders`.
- `GET/POST/PUT /members…` (semua respons anggota) memuat `balance`, saldo belanja saat ini.
- `GET /reports/dashboard`: setiap baris `recent_sales` memuat `member` (`{id, member_number, name}` atau null) dan `payment_methods` (daftar unik `cash`/`qris`/`wallet`).

## 0.9.0 — 2026-12-11 (kontrak frontend)

Ditambahkan (tidak memutus kontrak):
- **Audit log** (khusus admin, hanya baca, 30 permintaan/menit):
  - `GET /audit-logs` dengan filter:
    - `action`: persis, atau awalan yang diakhiri titik (`wallet.`);
    - `user_id`;
    - `auditable_type` + `auditable_id` (wajib berpasangan);
    - `from`/`to` (`Y-m-d`, WIB).
  - Urutan bawaan `-created_at`, berpaginasi, mendukung `format=csv`.
  - Baris berisi `id`, `action`, `user {id, name, username}` (null untuk proses sistem), `auditable {type, id}` (null bila tanpa objek), `old_values`, `new_values`, `ip_address`, `created_at`.
  - `auditable.type` berupa nama pendek snake_case, mis. `member`, `wallet`, `sale`, `user`.
  - `GET /audit-logs/actions`: `data` berisi daftar aksi yang pernah tercatat, urut abjad.
- **Akun staf** (khusus admin; peran `admin`/`kasir` saja):
  - `GET /users` (filter `q`, `role`, `is_active`);
  - `POST /users` `{username, name, role}` → 201, `meta.temporary_password`, `must_change_password: true`;
  - `GET /users/{id}`, `PUT /users/{id}` `{name, role}`;
  - `POST /users/{id}/activate`, `POST /users/{id}/deactivate`;
  - `POST /users/{id}/reset-password` → `data {username, temporary_password}`.
  - Akun anggota pada endpoint ini → 404.
  - Aksi terhadap akun sendiri (nonaktifkan, ubah peran, reset password) → 422 `VALIDATION_FAILED`.
  - Kode error baru, keduanya 409:
    - `LAST_ADMIN_REQUIRED`: menonaktifkan atau menurunkan admin aktif terakhir;
    - `USER_HAS_OPEN_SHIFT`: menonaktifkan akun yang shift-nya masih terbuka.
  - Nonaktifkan dan reset password mengakhiri sesi akun itu.
  - Audit: `user.created`, `user.role_changed`, `user.status_changed`, `user.password_reset`.
- `GET /sales?member_id=`: hanya penjualan atas nama anggota, yaitu yang dibayar dengan saldonya atau berasal dari pesanan onlinenya.
- `GET /me/wallet` dan `GET /members/{id}/wallet` mendapat `salary_topup`:
  - `period` (bulan berjalan WIB, `YYYY-MM`);
  - `expected_amount` (`salary_deduction_amount` anggota);
  - `status` `credited|pending`;
  - `credited_amount`, `credited_at` (null bila belum dikredit).

## 0.8.1 — 2026-12-11

Ditambahkan (tidak memutus kontrak):
- `GET /reports/stock` mengembalikan `valuation { method, description, as_of }`. `method` saat ini selalu `current_purchase_price`: nilai persediaan = stok fisik × harga beli yang tercatat pada `as_of` (ISO 8601, WIB).
- CSV `GET /reports/stock?format=csv` mendapat kolom terakhir `dasar_nilai` berisi keterangan yang sama beserta waktu laporan dibuat.

## 0.8.0 — 2026-12-11 (Milestone 8)

Ditambahkan (khusus admin; dibatasi 30 permintaan/menit per pengguna):
- `GET /reports/dashboard`:
  - penjualan hari ini (`transactions`, `online_transactions`, `total`);
  - `active_members`, `wallet_outstanding`;
  - `low_stock { count, items[5] }`;
  - `orders_to_prepare`, `orders_ready_for_pickup`;
  - `chart_7d`, `chart_30d`;
  - `recent_sales[10]`, `top_products_30d[5]`.
- Parameter rentang laporan: `range=today|7d|30d|month|custom` (default `today`) dengan `from`/`to` (`Y-m-d`, wajib untuk `custom`, maksimal 366 hari). Semua tanggal memakai zona toko (WIB).
- `GET /reports/sales` mengembalikan:
  - `summary` (`transactions`, `subtotal`, `discount`, `total`, `cost`, `gross_profit`, `voided {count,total}`, `returned {count,total}`);
  - `by_day` (setiap tanggal dalam rentang, termasuk yang nol);
  - `by_payment_method` (`cash`/`qris`/`wallet`);
  - `by_channel { cashiers[], online }`.
- `GET /reports/sales/products` — produk terlaris: `quantity`, `transactions`, `revenue`, `cost`, `gross_profit`; berpaginasi.
- `GET /reports/sales/transactions` (filter `status`, `source`, `cashier_id`) — rincian `payments { cash, qris, wallet }`, `cost`, `gross_profit`.
- `GET /reports/stock` (filter `q`, `category_id`, `is_active` default aktif, `low_stock`; urut `name`, `sku`, `stock_on_hand`, `stock_value`) — `stock_available`, `stock_value` = harga beli × stok fisik, `totals`.
- `GET /reports/wallets` (filter `q`, `status`, `work_unit_id`) — `credit`/`debit` dalam rentang, `balance` saat ini, `totals`.
- `format=csv` pada semua endpoint laporan di atas (kecuali dashboard) dan pada daftar yang sudah ada, dengan hak akses daftar masing-masing:
  - `GET /products/{id}/stock-movements` (kartu stok);
  - `GET /shifts`;
  - `GET /members/{id}/wallet/transactions`, `GET /me/wallet/transactions`;
  - `GET /salary-topups`;
  - `GET /orders`.
  - Format: UTF-8 dengan BOM, pemisah koma, waktu WIB `Y-m-d H:i:s`, seluruh hasil filter (tanpa paginasi).
  - Maksimal 50.000 baris; lebih dari itu ditolak 422 `VALIDATION_FAILED`.
  - Sel teks yang diawali `=`, `+`, `-`, `@` diberi awalan `'`.
- `GET /health`: field `backup` (`ok`, `stale`, `missing`); informatif, tidak mengubah `status`.

Diubah:
- Semua respons API membawa `X-Request-Id` (diteruskan dari permintaan bila formatnya aman, selain itu dibuat baru) serta header `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`; `Strict-Transport-Security` di production lewat HTTPS.

## 0.7.0 — 2026-12-11 (Milestone 7)

Ditambahkan (khusus admin):
- `GET /salary-topups/periods` — periode yang bisa dipilih (2 bulan lalu s.d. bulan depan) dengan status `open`/`draft`/`locked` dan total yang sudah dikredit.
- `GET /salary-topups` (filter `period`, `status`) dan `POST /salary-topups` (201; multipart `period`, `label?`, `file`).
  - CSV: `periode, no_anggota, nama, unit_kerja, nominal_potong`.
- `GET /salary-topups/{id}` — `reconciliation { total_rows, valid_rows, invalid_rows, total_credit, total_invalid_amount, funds_received, surplus }`.
- `GET /salary-topups/{id}/items` (filter `is_valid`, `has_warnings`) — `errors[]` dan `warnings[]` per baris.
- `GET /salary-topups/{id}/invalid-items.csv`.
- `POST /salary-topups/{id}/confirm` — header `Idempotency-Key`; `{ funds_received }`.
  - Error: `RECONCILIATION_MISMATCH`, `PERIOD_ALREADY_CONFIRMED`, `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED`, `IMPORT_STALE`, `IMPORT_EMPTY`.
- `POST /salary-topups/{id}/cancel` — hanya draft.

Diubah:
- Mutasi saldo bertipe `topup_salary` kini muncul dengan `reference_type = salary_topup_batch`.

## 0.6.0 — 2026-12-11 (Milestone 6)

Ditambahkan:
- Katalog anggota:
  - `GET /catalog/products` (filter `q`, `category_id`, `in_stock`; urut `name`, `selling_price`) — `price`, `stock_available`, `in_stock`, `photo_url`; tanpa harga beli dan stok fisik.
  - `GET /catalog/categories`, `GET /store` (jam buka, batas reservasi).
- Pesanan online (aplikasi anggota):
  - `POST /me/orders/preview` — `{ items[] }` → item dengan harga saat ini dan `total`.
  - `POST /me/orders` (201; 200 bila pengulangan) — header `Idempotency-Key`; `{ items[], payment_method: wallet|qris|pay_at_store, pin? }`.
  - `GET /me/orders`, `GET /me/orders/{id}` (polling QRIS), `POST /me/orders/{id}/cancel` — `{ reason? }`.
- Pesanan online (staf):
  - `GET /orders` (filter `q`, `status`, `payment_method`, `from`, `to`), `GET /orders/{id}`.
  - `POST /orders/{id}/status` — `{ status: preparing|ready_for_pickup }`.
  - `POST /orders/{id}/complete` — `{ pickup_code }` untuk pesanan saldo/QRIS.
  - `POST /orders/{id}/cancel` (admin) — `{ reason }`.
- `Order`: `number`, `status` (`pending_payment`, `paid`, `preparing`, `ready_for_pickup`, `completed`, `cancelled`, `expired`), `payment_method`, `total`, `pickup_code` (hanya untuk pemesan), `reservation_expires_at`, `items`, `qris`, `sale_number`, `history`, info refund.
- Kode error baru: `ORDER_NOT_PAYABLE` (409), `ORDER_INVALID_TRANSITION` (409), `ORDER_EXPIRED` (409), `PICKUP_CODE_INVALID` (422). Kini dipakai: `ORDER_NOT_CANCELLABLE` (409), `PAY_CODE_NOT_OWNER` (422).

Diubah:
- `POST /sales`: menerima `order_id` + `pickup_code` (tanpa `items`, `discount`, `supervisor`) untuk pesanan bayar di toko. `items` kini wajib hanya bila `order_id` kosong.
- `POST /sales` menolak stok yang sedang dipesan online (`STOCK_INSUFFICIENT`).
- `POST /pay-tokens/claim` dan `POST /pos-bills` menerima `order_id` opsional; kode/tagihan harus milik anggota pemesan (`PAY_CODE_NOT_OWNER`).
- `Product.stock_available` kini dikurangi reservasi pesanan online.
- `Sale`: menambah `order { id, number }`; `cash_shift_id` bisa kosong untuk pesanan yang dibayar online. Penjualan tanpa shift tidak bisa di-void (`VOID_NOT_ALLOWED`).
- Ringkasan shift: menambah `order_refunds_cash`; `cash_out` dan `expected_cash` memasukkan pengembalian tunai pesanan QRIS yang dibatalkan admin.

## 0.5.0 — 2026-12-11 (Milestone 5)

Ditambahkan:
- QRIS di kasir:
  - `POST /qris-payments` (201; 200 bila pengulangan) — header `Idempotency-Key`; `{ amount }` → `id`, `order_id`, `status`, `qr_string`, `qr_url`, `expires_at`.
  - `GET /qris-payments/{id}` — untuk polling; status `pending` → `paid`, atau `expired`/`cancelled`/`failed`; `sale_number` bila sudah dipakai.
  - `POST /qris-payments/{id}/cancel`.
- `POST /webhooks/midtrans` — notifikasi Midtrans (tanpa autentikasi, diperiksa lewat signature). Bukan untuk frontend.
- Kode error baru:
  - `QRIS_PAYMENT_INVALID` (422), `QRIS_PAYMENT_NOT_PAID` (409), `QRIS_PAYMENT_USED` (409), `QRIS_PAYMENT_PAID` (409)
  - `PAYMENT_GATEWAY_ERROR` (502), `WEBHOOK_SIGNATURE_INVALID` (403)

Diubah:
- `POST /sales`: `payments[].method` kini menerima `qris` dengan `qris_payment_id` (QRIS yang sudah `paid`; `amount` harus sama dengan nominalnya). Maksimal satu QRIS per penjualan.
- `Sale.payments[]` memuat `qris_payment_id`; `reversal` memuat `qris_refunded_cash`.
- Ringkasan shift:
  - menambah `qris_unallocated: { count, amount }`;
  - `cash_out`, `expected_cash`, dan `returns_cash_refunded` kini memasukkan porsi QRIS yang dikembalikan tunai.

## 0.4.0 — 2026-12-11 (Milestone 4)

Ditambahkan:
- Saldo anggota (aplikasi anggota):
  - `GET /me/wallet` — saldo dan status PIN (`is_set`, `is_locked`, `locked_until`).
  - `GET /me/wallet/transactions` (filter `type`, `from`, `to`; urut `created_at`).
  - `PUT /me/wallet/pin` — `{ current_pin?, pin, pin_confirmation }`.
  - `POST /me/pay-tokens` (201) — `{ pin }` → kode bayar 12 digit, berlaku 60 detik.
  - `GET /me/pay-tokens/{id}` — status `active`/`claimed`/`used`/`cancelled`/`expired`; bila `used`: nomor struk, total, saldo terpakai, sisa saldo.
  - `GET /me/pos-bills/{code}`, `POST /me/pos-bills/{code}/authorize` — `{ pin }`.
- Pembayaran saldo di kasir:
  - `POST /pay-tokens/claim` — `{ code, amount_due }` → `id`, anggota, `wallet_amount`, `claim_expires_at`.
  - `POST /pay-tokens/{id}/cancel`.
  - `POST /pos-bills` (201) — `{ amount }`; `GET /pos-bills/{id}`; `POST /pos-bills/{id}/cancel`.
- Saldo anggota (admin):
  - `GET /members/{id}/wallet`, `GET /members/{id}/wallet/transactions`.
  - `POST /members/{id}/wallet/adjustments` (201; 200 bila pengulangan) — header `Idempotency-Key`; `{ amount, reason }`.
  - `POST /members/{id}/wallet/reset-pin`.
  - `GET /wallets/reconciliation` (`date?`).
- Impor saldo awal: `POST /imports/opening-balances` (kolom `no_anggota, saldo, tanggal_cutoff`).
- Tipe mutasi saldo: `opening_balance`, `topup_salary`, `purchase`, `refund`, `adjustment`.
- Kode error mulai dipakai: `WALLET_INSUFFICIENT` (409), `WALLET_EMPTY` (422), `PIN_INVALID` (422), `PIN_LOCKED` (423), `PIN_NOT_SET` (422), `PAY_CODE_INVALID` (422), `PAY_CODE_EXPIRED` (422), `PAY_CODE_USED` (409), `POS_BILL_EXPIRED` (422), `POS_BILL_CLOSED` (409), `MEMBER_INACTIVE` (403), `RECONCILIATION_MISMATCH` (422).

Diubah:
- `POST /sales`: `payments[].method` kini menerima `wallet` dengan `pay_token_id` atau `pos_bill_id` (maksimal satu pembayaran saldo).
- `Sale` memuat `member` dan `payments[].pay_token_id`/`pos_bill_id`; `reversal` memuat `wallet_refunded`.
- Struk: `member` dan `wallet_balance_after` kini terisi bila bayar dengan saldo.
- `ImportBatch` memuat `total_amount` dan `control_total`. `POST /imports/{id}/commit` menerima `{ control_total? }` (wajib untuk impor saldo awal).

## 0.3.0 — 2026-12-11 (Milestone 3)

Ditambahkan:
- Shift kasir:
  - `POST /shifts` (201) — `{ opening_cash }`. Error `SHIFT_ALREADY_OPEN` (409).
  - `GET /shifts/current` — shift terbuka milik pengguna dengan `summary`, atau `{ data: null }`.
  - `GET /shifts` (filter `user_id` khusus admin, `status`, `from`, `to`), `GET /shifts/{id}`.
  - `POST /shifts/{id}/close` — `{ counted_cash, note? }`. Error `SHIFT_CLOSED` (409).
- Keranjang tertahan: `GET /held-carts`, `POST /held-carts` (201), `PUT /held-carts/{id}`, `DELETE /held-carts/{id}` (204) — `{ label?, items: [{ product_id, quantity }], discount?: { type, value } }`.
- Penjualan:
  - `POST /sales/preview` — `{ items, discount? }` → subtotal, diskon, total, `max_discount_without_authorization`, `requires_authorization`.
  - `POST /sales` (201; 200 bila pengulangan) — header `Idempotency-Key`; `{ items, discount?, payments: [{ method: "cash", amount, cash_received }], supervisor?: { username, password } }`.
  - `GET /sales` (filter `q`, `status`, `cashier_id`, `cash_shift_id`, `from`, `to`), `GET /sales/{id}`, `GET /sales/{id}/receipt`.
  - `POST /sales/{id}/void`, `POST /sales/{id}/return` — header `Idempotency-Key`; `{ reason, supervisor? }`.
- Tipe mutasi stok: `sale_out`, `sale_return_in` (referensi `sale` dan `sale_reversal`).
- Kode error baru: `IDEMPOTENCY_KEY_REUSED` (422), `SHIFT_CLOSED` (409), `SALE_ALREADY_REVERSED` (409), `VOID_NOT_ALLOWED` (409), `RETURN_PERIOD_EXPIRED` (422). Mulai dipakai: `SHIFT_NOT_OPEN` (409), `SHIFT_ALREADY_OPEN` (409), `PAYMENT_TOTAL_MISMATCH` (422), `SUPERVISOR_AUTH_FAILED` (403).
- Header respons `Idempotent-Replayed: true|false` pada pembuatan penjualan, void, dan retur.

## 0.2.0 — 2026-12-10 (Milestone 2)

Diubah:
- `Product` kini memuat `stock_available` (sementara = `stock_on_hand`; reservasi online mulai M6) dan `is_low_stock`.
- `GET /products` menerima filter `low_stock`.

Ditambahkan:
- Supplier: `GET /suppliers` (filter `q`, `is_active`), `POST /suppliers` (201), `PATCH /suppliers/{id}`. Tidak ada hapus.
- Pembelian:
  - `GET /purchases` (filter `q`, `supplier_id`, `from`, `to`, `status`), `GET /purchases/{id}`.
  - `POST /purchases` (201) — `{ supplier_id, invoice_number?, purchased_on, notes?, items: [{ product_id, quantity, unit_cost }] }`; total dihitung server.
  - `POST /purchases/{id}/void` — `{ reason }`.
- Stok:
  - `GET /products/{id}/stock-movements` (kartu stok; filter `type`, `from`, `to`).
  - `POST /products/{id}/stock-adjustments` (201) — `{ quantity, reason, note }`.
- Opname:
  - `GET /stocktakes` (filter `status`), `POST /stocktakes` (201), `GET /stocktakes/{id}`.
  - `GET /stocktakes/{id}/items` (filter `has_difference`), `PUT /stocktakes/{id}/items` — `{ items: [{ product_id, counted_quantity|null }] }`.
  - `POST /stocktakes/{id}/confirm`, `POST /stocktakes/{id}/cancel`.
- Tipe mutasi stok: `purchase_in`, `purchase_void`, `adjustment`, `stocktake`.
- Kode error: `PURCHASE_ALREADY_VOIDED` (409), `STOCKTAKE_CLOSED` (409), `STOCKTAKE_EMPTY` (422).

## 0.1.0 — 2026-12-10 (Milestone 1)

Diubah:
- `User` (`/me`, login) kini memuat `must_change_password` dan `member` (`member_number`, `work_unit`, `status`) untuk akun anggota.
- Akun dengan `must_change_password: true` mendapat 403 `PASSWORD_CHANGE_REQUIRED` di semua endpoint kecuali `/me`, `/auth/logout`, dan `/auth/change-password`.
- Login akun tanpa password (anggota hasil impor) memberi 401 `INVALID_CREDENTIALS`.

Ditambahkan:
- `POST /auth/change-password` — `{ current_password, password, password_confirmation }` → `{ data: User }`.
- Master data `work-units`, `categories`, `units`: `GET` (filter `q`, `is_active`, paginasi), `POST`, `PATCH /{id}`. Tidak ada hapus.
- Anggota: `GET /members` (filter `q`, `status`, `work_unit_id`, `sort`), `POST /members` (201, password sementara di `meta.temporary_password`), `GET`/`PATCH /members/{id}`, `POST /members/{id}/activate`, `/deactivate`, `/reset-password`.
- Produk: `GET /products` (filter `q`, `category_id`, `is_active`, `is_online`, `is_favorite`, `sort`), `GET /products/lookup?barcode=`, `POST /products`, `GET`/`PATCH /products/{id}`, `POST /products/{id}/barcodes`, `DELETE /products/{id}/barcodes/{barcode}`, `POST`/`DELETE /products/{id}/photo` (multipart).
- Impor: `POST /imports/products`, `POST /imports/members` (multipart `file`), `GET /imports`, `GET /imports/{id}`, `GET /imports/{id}/rows`, `GET /imports/{id}/invalid-rows.csv`, `POST /imports/{id}/commit`, `POST /imports/{id}/cancel`.
- Paginasi daftar: `page`, `per_page` (default 25, maks 100), `sort` (awalan `-` untuk menurun); respons `{ data, links, meta }`.
- Kode error: `PASSWORD_CHANGE_REQUIRED` (403), `IMPORT_STALE` (409), `IMPORT_CANCELLED` (409), `IMPORT_EMPTY` (422). Mulai dipakai: `IMPORT_ALREADY_COMMITTED` (409), `STOCK_INSUFFICIENT` (409).

## 0.0.1 — 2026-12-10 (Milestone 0)

Ditambahkan:
- Prefix `/api/v1`, autentikasi cookie sesi Sanctum (SPA) dengan `GET /sanctum/csrf-cookie`.
- `POST /api/v1/auth/login` — `{ username, password }` → `{ data: User }`. Error: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403), `VALIDATION_FAILED` (422), `TOO_MANY_REQUESTS` (429).
- `POST /api/v1/auth/logout` → 204.
- `GET /api/v1/me` → `{ data: User }` dengan `roles` (`admin`/`kasir`/`anggota`).
- `GET /api/v1/health` → `{ status, database, time }`; 503 `SERVICE_UNAVAILABLE` bila database tidak terhubung.
- Skema error seragam `ApiError` `{ message, code, errors? }` dan daftar kode stabil.
- Waktu dikirim dalam ISO 8601 UTC.
