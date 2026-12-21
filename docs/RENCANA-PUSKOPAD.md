# Rencana PUSKOPAD: ekspor format pelaporan dan bridging (backend)

Disusun 21 Desember 2026. Status: **rencana, belum disetujui per milestone.** Dokumen pasangan untuk frontend ada di repo `koperasi-soepraoen`, `docs/RENCANA-PUSKOPAD.md`.

Aturan kerja tetap mengikuti `docs/spec.md`:
- Rencana tiap milestone disetujui dulu, baru kode ditulis.
- Satu milestone per sesi.
- Test, Pint, dan Larastan dijalankan sebelum menyatakan selesai.
- Keputusan dicatat di `docs/ASUMSI.md`, perubahan kontrak di `docs/CHANGELOG-API.md`.
- Tidak ada dependensi baru tanpa izin.

## 1. Latar belakang

PRIMKOP Kartika dr. Soepraoen memakai dua modul PUSKOPAD di `rst.primkopadkodamv.com`:
- **USIPA** untuk anggota, simpanan, pinjaman, dan tagihan;
- **Toko** untuk kasir, kredit belanja, kupon, persediaan, dan laporan.

Keduanya aplikasi web dengan login dan CAPTCHA, **tanpa API**.

Keputusan pemilik proyek (kuesioner bridging tahap 1 dan 2, 21 Desember 2026):
- Aplikasi kita menjadi acuan (*source of truth*) dan menggantikan toko PUSKOPAD. Datanya tetap harus sampai ke PUSKOPAD, dan pelaporan ke PUSKOPAD **wajib**.
- Format laporan toko **disamakan semua** dengan PUSKOPAD.
- Nomor anggota = NRP/No Anggota USIPA. Kolom NRP, pangkat, satker, dan empat status (Aktif/Mutasi/Pensiun/Meninggal Dunia) disimpan.
- Pinjaman dicatat di aplikasi kita lalu diunggah ke USIPA. Pinjaman umum mengikuti aturan USIPA.
- Saldo awal per 31 Desember 2026; aplikasi dipakai mulai Januari 2027.
- Anggota baru diunggah ke USIPA setiap Senin; rekonsiliasi simpanan setiap tanggal 5.
- Fitur baru akan dibuat: kredit belanja potong gaji (masuk daftar potongan gabungan), kupon, Toko Sekunder, titipan, dan fitur persediaan lanjutan. **Rencana dokumen ini tidak membuat fitur-fitur itu;** laporannya ikut dikerjakan di milestone fitur masing-masing.

Acuan format: `docs/referensi/format-laporan-toko-puskopad.md` (disalin bersama dokumen ini). Isinya hasil pemeriksaan cetak laporan toko PUSKOPAD.

Dua rencana di dokumen ini:
- **Bagian A, Ekspor format PUSKOPAD:** laporan dan berkas yang bisa diunduh admin lalu diserahkan atau diunggah ke PUSKOPAD. Ini jalur yang bisa dipakai **sekarang**.
- **Bagian B, Bridging (PUSKOPAD mengambil data dari aplikasi kita):** API baca-saja yang dipanggil sistem PUSKOPAD. Jalur ini butuh pihak PUSKOPAD membuat pemanggilnya.

## 2. Prasyarat: data anggota (Tahap U1)

Bagian A3 dan seluruh Bagian B butuh kolom anggota yang belum ada. Tahap **U1 Anggota** (rencana bridging USIPA) harus selesai lebih dulu:
- `nrp` (NRP/NIP/No Anggota USIPA; bisa 18 digit atau 1–3 digit, unik);
- `usipa_customer_id` (ID Pelanggan USIPA, nullable sampai tersedia);
- `rank` (pangkat; master 27 pangkat);
- `satker` (terpisah dari `work_unit`);
- `membership_status` (`active`/`mutation`/`retired`/`deceased`).

Milestone E1 dan E2 **tidak** bergantung pada U1, kecuali kolom pangkat/NRP di laporan rekap belanja anggota. Kolom itu ditampilkan "–" sampai U1 selesai.

## 3. Bagian A: Ekspor format PUSKOPAD

### A.1 Prinsip

- Memakai lapisan ekspor yang sudah ada (`App\Http\Support\Export`: `Report`, `Table`, `XlsxWriter`, `PdfWriter`, Blade `exports/report.blade.php`) dan parameter `format=csv|xlsx|pdf`. Tidak ada library baru.
- **Gaya PUSKOPAD menjadi gaya standar semua ekspor**, bukan varian tersendiri, karena pemilik proyek meminta "samakan semua".
- CSV tidak diubah: header snake_case dan nilai mentah, untuk olah data.
- Uang tetap integer rupiah di server. Format "1.000.000" atau "Rp 1.000.000" hanya di keluaran.

### A.2 Milestone

| # | Milestone | Isi | Selesai bila |
|---|---|---|---|
| **E1** | Gaya PUSKOPAD | Kop, judul, baris info, tabel, baris total, dan tanda tangan mengikuti pola PUSKOPAD di PDF dan Excel, untuk semua ekspor yang sudah ada | Semua ekspor lama terunduh dengan gaya baru; test ekspor hijau; contoh PDF/Excel diperiksa visual |
| **E2** | Laporan toko format PUSKOPAD | Menyesuaikan kolom laporan yang ada dan menambah laporan toko yang belum ada (tabel A.4) | Tiap laporan cocok dengan tabel acuan kolom demi kolom |
| **E3** | Berkas format USIPA | Unduh anggota, simpanan, dan pinjaman dalam susunan kolom template impor USIPA | Berkas berhasil diimpor ke USIPA (uji bersama pemilik proyek) |
| **E4** | Laporan fitur baru | Limit kredit, kupon, angsuran macet, pelanggan kredit, kartu angsuran, kwitansi tagihan | Dikerjakan di milestone fitur masing-masing, memakai gaya E1 |

### A.3 E1: gaya PUSKOPAD (rincian)

**Konfigurasi** (`config/koperasi.php`, blok `store` dan `export`, semuanya lewat `.env`):
- `store.cooperative_name` = "PRIMKOP KARTIKA dr. SOEPRAOEN";
- `store.address`, `store.phone`, `store.email` (baru);
- `export.logo_path` (baru; berkas di `storage/app/branding/`, bukan di repo kalau logo dianggap aset klien);
- `export.city` = "Malang";
- `export.signer_title` = "Kalak Toko" dan `export.signer_name`;
- `export.approver_title` = "Pengurus Koperasi" (baru, untuk "Mengetahui,").

**PDF** (`exports/report.blade.php`):
- Kop: logo di kiri, nama koperasi tebal 14–16 pt dan alamat/telepon/email di tengah, garis hitam di bawah.
- Judul huruf besar, tebal, rata tengah.
- Baris info dua kolom: filter di kiri; di kanan "Tanggal Cetak: dd/mm/yyyy HH:mm WIB" dan total ringkas.
- Tabel Arial 8–9 pt, garis hitam 1 px, judul kolom berlatar #f0f0f0 dan tebal, angka rata kanan.
- Baris "TOTAL KESELURUHAN" tebal berlatar abu.
- Tanda tangan di kanan: "Malang, dd Bulan yyyy" / jabatan / ruang tanda tangan / nama bergaris bawah.
- Opsi `Report::approver()` untuk blok "Mengetahui, Pengurus Koperasi ( ..... )".
- Orientasi per laporan: `Report::landscape()` sudah ada, cukup diperiksa per laporan.
- Yang dipertahankan: nomor halaman dan pemotongan tabel per halaman (batas `EXPORT_PDF_MAX_ROWS`).

**Excel** (`XlsxWriter`):
- Baris 1–3 digabung selebar tabel: nama koperasi, judul, dan info filter beserta tanggal unduh.
- Berikutnya ringkasan, kepala tabel, data, dan baris TOTAL KESELURUHAN (SUBTOTAL tetap).
- Tanda tangan di bawah tabel.
- *Fit to width*.
- Sheet "Ringkasan" terpisah dihapus; ringkasan pindah ke atas tabel.

**Test:** perbarui `tests/Feature/ReportExportTest.php` untuk posisi kop, penggabungan sel, baris total, dan teks tanda tangan.

**Keputusan terbuka E1:**
1. *Freeze pane* dan autofilter tidak ada di Excel PUSKOPAD. Dihapus (persis sama) atau dipertahankan (lebih enak dipakai)? Usulan: **dipertahankan**, karena tidak terlihat saat dicetak.
2. Logo: pakai logo Kartika yang sama dengan PUSKOPAD? Perlu berkas resminya dari pemilik proyek.
3. Nama penanda tangan: tetap dari `.env`, atau dari profil pengguna "Kalak Toko" seperti PUSKOPAD? Usulan: **`.env`** dulu.

### A.4 E2: pemetaan laporan toko

| Laporan PUSKOPAD | Kertas | Di aplikasi kita | Tindakan |
|---|---|---|---|
| Daftar Persediaan Barang Toko Primer | A4 potret | `GET /reports/stock` | Kolom: No, Kode, Barcode, Nama Barang, Kategori, Stok, Satuan, HPP, HPJ, Nominal HPP. Total stok dan nominal HPP |
| Laporan Riwayat Belanja Barang | A4 lanskap | `GET /purchases` (belum ada ekspor) | Ekspor baru. Kolom: No, ID Faktur, Jenis, Tanggal, Jatuh Tempo (Excel), Nama Pemasok, Metode Bayar, Qty Item, Total Belanja, Modal (HPP), Nilai Jual (HPJ), Estimasi Jasa. Ringkasan: total faktur, total belanja, estimasi jasa |
| Daftar Stok Opname (lembar kerja) | A4 potret | `GET /stocktakes/{id}/items` | Ekspor baru. Kolom: No, Kode, Nama Barang, Satuan, Mutasi [Bln Lalu, Belanja (+), Jual (−), Sisa], Sisa Fisik (kosong). Tanda tangan: Petugas dan Penanggung Jawab Toko |
| Laporan Riwayat Stok Opname | A4 lanskap | `GET /stocktakes` | Ekspor baru. Kolom: No, Tanggal, No. Opname, Nama Produk, Stok Sistem, Stok Fisik, Selisih, HPP, HPJ, Selisih×HPP, Selisih×HPJ, Petugas. Ringkasan selisih |
| Laporan Barang Terjual | A4 | `GET /reports/sales/products` | Kolom: No, Kode Barang, Nama Barang, Barcode, Kategori, Qty, Satuan, Total HPP, Total HPJ, Total Jasa. Ringkasan: Penjualan (HPJ), Modal (HPP), Jasa, Qty |
| Laporan Riwayat Transaksi Penjualan | A4 potret | `GET /reports/sales/transactions` | Kolom: No, ID Transaksi, Tanggal, Pelanggan, Kasir, Pembayaran, Total, Status. Tanda tangan Petugas/Kasir dan Pengurus |
| Laporan Rekapitulasi Belanja Anggota | A4 lanskap | belum ada | Endpoint baru `GET /reports/member-purchases`. Kolom: No, Nama, Pangkat, NRP/NIP, Jml Trans., Tunai, Kredit, Kupon, Transfer, Total Belanja, Total Jasa. Kolom Kredit/Kupon/Transfer bernilai 0 sampai fiturnya ada; Saldo dan QRIS dipetakan sesuai keputusan 4 |
| Laporan Rekapitulasi Bulanan Toko | A4 potret | sebagian di `GET /reports/sales` | Endpoint baru `GET /reports/monthly?period=YYYY-MM`. Baris: Penjualan, HPP, Qty Terjual, Pembelian/Kulakan, Jasa (Penjualan − HPP), dirinci tunai/kredit |
| Laporan Shift Kasir | — | ekspor shift ada | Sesuaikan ke gaya E1. Format tutup shift A4 PUSKOPAD belum terlihat; ambil contoh setelah ada shift |

**Keputusan terbuka E2:**
4. Cara bayar kita (tunai, saldo anggota, QRIS, campuran) dipetakan ke kolom PUSKOPAD (Tunai, Kredit, Kupon, Transfer). Usulan: Saldo → **Kupon** bila kupon kelak memakai saldo terpisah; sampai itu diputuskan, tampilkan kolom tambahan "Saldo". QRIS → Transfer.
5. "Jasa" = HPJ − HPP (laba kotor). Pastikan sama dengan definisi PUSKOPAD (terlihat sama di laporan bulanan Oktober 2026).

### A.5 E3: berkas format USIPA

Tujuannya admin cukup mengunduh berkas dari aplikasi kita, lalu mengunggahnya ke USIPA lewat fitur Import yang sudah ada di sana.

| Berkas | Dipakai untuk | Susunan kolom (ikuti template USIPA persis, termasuk teks judul kolom) |
|---|---|---|
| Anggota baru | Unggah mingguan (Senin) | Nama Anggota, Email, Pangkat, NRP/No Anggota, Satker, Tempat Lahir, Tanggal Lahir, Alamat, Jenis Kelamin, Agama, Telepon, Limit USIPA. Filter: anggota yang dibuat sejak unggahan terakhir |
| Simpanan | Setoran bulanan / rekonsiliasi | ID Pelanggan (Tidak Boleh Dirubah), Nama (Tidak Boleh Dirubah), NRP/No Anggota (Tidak Boleh Dirubah), Simpanan Pokok, Simpanan Wajib, Simpanan Sukarela, Tanggal (YYYY-MM-DD) |
| Pinjaman & angsuran | Unggah pinjaman baru | ID Pelanggan, Nama, NRP, Pangkat, Tanggal Pengajuan, Jumlah Pinjaman, Tenor, Bunga %, Total Bunga, Tenor Sudah Dibayar, Sisa Pokok, Sisa Bunga, Biaya Admin, Biaya Asuransi, Metode Asuransi, Sisa Asuransi, Pencairan Bersih, Jenis Bayar (BS/PG), ditambah sheet "Data Anggota" |

Endpoint usulan: `GET /exports/usipa/{members|savings|loans}?format=xlsx&since=…&period=…`. Hanya admin. Setiap unduhan dicatat di audit log.

**Keputusan terbuka E3:**
6. Template USIPA berformat `.xls` lama. Apakah Import USIPA menerima `.xlsx`? openspout tidak bisa menulis `.xls`. Perlu dicoba dengan satu berkas uji. Kalau hanya `.xls`, pilihannya: pengguna menyimpan ulang sebagai `.xls` di Excel, atau menambah dependensi (dengan izin).
7. Isi kolom Simpanan Pokok/Wajib/Sukarela untuk impor: **saldo** (template September berisi saldo) atau **setoran periode**? Harus dipastikan dengan PUSKOPAD, karena salah pilih akan menggandakan saldo.
8. Data pribadi (tempat/tanggal lahir, agama, alamat) hanya diekspor kalau memang disimpan di U1.

## 4. Bagian B: Bridging, PUSKOPAD mengambil data dari aplikasi kita

### B.1 Bentuk

API **baca-saja** khusus integrasi, terpisah dari API frontend:
- prefix `/api/bridging/v1`;
- dipanggil server PUSKOPAD secara terjadwal (*pull*);
- aplikasi kita tidak pernah menulis ke sistem PUSKOPAD lewat jalur ini.

Selama PUSKOPAD belum membuat pemanggilnya, **Bagian A tetap menjadi jalur resmi** (berkas Excel).

### B.2 Keamanan

- **Klien integrasi:** tabel `integration_clients` (nama, status, `allowed_ips`, `last_used_at`). Token memakai Sanctum `personal_access_tokens` (sudah terpasang) dengan *ability* per cakupan: `bridging:members`, `bridging:savings`, `bridging:loans`, `bridging:deductions`, `bridging:store`.
- Token hanya ditampilkan sekali saat dibuat, bisa dicabut, dan bisa diberi masa berlaku.
- **Batas IP:** middleware menolak IP di luar `allowed_ips` (kosong = tolak semua).
- **HTTPS saja.** Rate limit terpisah (`throttle:bridging`, misalnya 60/menit).
- **Audit akses:** setiap panggilan dicatat (klien, endpoint, parameter, jumlah baris, IP, waktu) di tabel `integration_access_logs`, yang bisa dilihat admin.
- **Data minimal:** tanpa password/PIN, tanpa data pribadi yang tidak diperlukan USIPA. Field pribadi hanya dikirim kalau cakupannya diberikan.
- Butuh perjanjian kerja sama atau persetujuan tertulis pengurus sebelum token produksi diberikan (bukan bagian kode; dicatat di `docs/ASUMSI.md`).

### B.3 Konvensi

- JSON; uang integer rupiah; tanggal ISO 8601 (UTC) ditambah `period` `YYYY-MM` untuk data bulanan.
- **Sinkron bertahap:** `?updated_since=<ISO>`, dengan paginasi kursor (`?cursor=`, `next_cursor`), urut `updated_at, id`.
- ID stabil: setiap baris membawa `id` kita, `member_no`/`nrp`, dan `usipa_customer_id` agar PUSKOPAD bisa mencocokkan.
- Data periode punya status `open`/`closed`. Hanya periode `closed` (sudah diposting) yang boleh dianggap final.
- Format error sama dengan API utama (`message`, `code`). Kode baru: `INTEGRATION_FORBIDDEN_IP`, `INTEGRATION_SCOPE_MISSING`, `PERIOD_NOT_CLOSED`.
- Kontrak terbit sebagai OpenAPI terpisah (`docs/bridging-openapi.json`). Cek dulu dukungan multi-API di Scramble yang terpasang; jangan mengarang opsi.

### B.4 Endpoint (usulan awal)

| Cakupan | Endpoint | Isi |
|---|---|---|
| — | `GET /ping` | Uji koneksi dan token |
| members | `GET /members` | id, member_no, nrp, usipa_customer_id, name, rank, satker, membership_status, joined_at, updated_at |
| savings | `GET /savings/balances?as_of=` | saldo pokok/wajib/sukarela per anggota |
| savings | `GET /savings/transactions?updated_since=` | mutasi simpanan (ledger) |
| loans | `GET /loans?updated_since=` | pinjaman: pokok, tenor, bunga, biaya admin, asuransi, status, sisa |
| loans | `GET /loans/{id}/installments`, `GET /loan-payments?updated_since=` | jadwal dan pembayaran angsuran |
| deductions | `GET /deductions?period=` | daftar potongan gabungan per anggota (simpanan wajib, angsuran, kredit belanja) dan realisasi bila periode `closed` |
| store | `GET /store/monthly?period=` | laporan bulanan toko (sama dengan E2) |
| store | `GET /store/member-purchases?period=` | rekap belanja per anggota (sama dengan E2) |
| store | `GET /store/sales?updated_since=` | ringkasan transaksi: tanpa item, atau dengan item bila diminta PUSKOPAD |
| store | `GET /store/stock?as_of=` | persediaan |
| store | `GET /store/credit?period=`, `GET /store/coupons?period=` | setelah fitur kredit belanja dan kupon ada |

Data endpoint bridging dan berkas ekspor E2/E3 harus berasal dari **query yang sama** (misalnya kelas `Query`/`Service` yang sudah ada), supaya angkanya pasti sama.

### B.5 Milestone

| # | Milestone | Selesai bila |
|---|---|---|
| **B1** | Fondasi: `integration_clients`, token dengan *ability*, middleware IP, throttle, log akses, `GET /ping`, OpenAPI bridging terbit, endpoint admin untuk kelola klien (`/integration-clients`: buat, cabut, lihat log) | Test: token tanpa ability ditolak, IP asing ditolak, token dicabut ditolak, setiap akses tercatat |
| **B2** | Anggota dan simpanan | Test sinkron bertahap (kursor, `updated_since`), angka = laporan simpanan |
| **B3** | Pinjaman dan daftar potongan | Angka potongan = berkas daftar potongan; periode `open` diberi tanda |
| **B4** | Toko | Angka = ekspor E2; endpoint kredit/kupon menyusul fiturnya |
| **B5** | Paket untuk PUSKOPAD | Dokumen kontrak integrasi (bahasa Indonesia, contoh curl dan PHP), lingkungan uji (*sandbox*) dengan data contoh, prosedur penerbitan dan rotasi token |

**Keputusan terbuka B:**
9. Apakah PUSKOPAD bersedia dan sanggup membuat pemanggil API? Siapa kontak teknisnya? (Tanpa ini, B1–B5 belum perlu dikerjakan; prioritaskan Bagian A.)
10. Data apa yang benar-benar mereka butuhkan, dan seberapa sering (harian/bulanan)? Daftar B.4 masih dugaan.
11. Apakah mereka bisa menerima *push* (webhook dari kita) sebagai ganti atau tambahan *pull*?
12. Alamat IP server PUSKOPAD untuk daftar izin.

## 5. Urutan kerja yang disarankan

1. **U1 Anggota** (prasyarat, rencana terpisah).
2. **E1** gaya PUSKOPAD.
3. **E2** laporan toko.
4. **E3** berkas format USIPA (uji impor bersama pemilik proyek).
5. **B1–B5** setelah PUSKOPAD menyetujui integrasi (keputusan 9–12).
6. **E4** bersamaan dengan fitur kredit belanja, kupon, Toko Sekunder, dan titipan.

Setiap milestone memperbarui `openapi.json` dan `docs/CHANGELOG-API.md` (versi minor), lalu memberi tahu frontend lewat `docs/API-REQUESTS.md` di repo frontend.

## 6. Catatan dan risiko

- **Bertentangan dengan spec:** `docs/spec.md` bagian 12 menyatakan simpanan tidak dapat ditarik, sedangkan pemilik proyek memilih membuat tindakan simpanan USIPA (mutasi/pensiun/meninggal/ambil simpanan). Ini perlu dicatat sebagai perubahan keputusan di tahap terkait, bukan di milestone ekspor.
- **Lingkup:** kebanyakan isi rencana ini di luar proposal awal. Sepakati jadwal dan biaya sebelum mulai.
- **Data pribadi:** berkas ekspor berisi data anggota. Unduhan hanya untuk admin, tercatat di audit log, dan tidak disimpan di server lebih lama dari yang diperlukan.

## 7. Memulai sesi

Contoh kalimat pembuka untuk sesi terpisah:

> Baca `docs/spec.md` dan `docs/RENCANA-PUSKOPAD.md`. Kerjakan milestone **E1**. Usulkan rencana rinci (file, perubahan, test) dan tunggu persetujuan sebelum menulis kode.
