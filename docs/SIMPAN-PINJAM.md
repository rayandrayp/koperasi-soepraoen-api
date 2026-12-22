# Proses Simpan Pinjam — Koperasi Soepraoen

Dokumen ini menjelaskan cara kerja unit simpan pinjam di aplikasi, untuk pengurus, admin koperasi, dan tim frontend. Atas permintaan klien (2026-12-12), simpan pinjam **ikut berjalan di tahap 1** bersama unit toko.

Status backend: **sudah selesai** (M9a simpanan dan pinjaman, M9b potong gaji simpan pinjam; kontrak API 0.12.1). Yang masih dibutuhkan untuk go-live ada di bagian 9 dan 10.

Rincian teknis per keputusan ada di [ASUMSI.md](ASUMSI.md) (bagian M9a dan M9b); perubahan kontrak API ada di [CHANGELOG-API.md](CHANGELOG-API.md).

---

## 1. Prinsip

- **Terpisah total dari saldo belanja.** Simpanan dan pinjaman tidak pernah menambah atau mengurangi saldo belanja (dompet) anggota, dan sebaliknya. Potong gaji simpan pinjam juga terpisah dari top-up potong gaji saldo belanja.
- **Simpanan tidak dapat ditarik** lewat sistem (pokok, wajib, maupun sukarela).
- **Pencairan pinjaman hanya dicatat.** Uangnya dikirim di luar sistem (transfer atau tunai); sistem menyimpan metode dan nomor referensinya.
- **Yang menyetujui pinjaman hanya admin.** Kasir tidak punya akses ke simpan pinjam.
- **Semua tercatat di buku mutasi (ledger)** yang tidak dapat diubah atau dihapus. Salah catat dikoreksi dengan baris pembalik beralasan, dan tercatat di audit log.
- **Angka aturan dapat diubah** tanpa mengubah program (lihat bagian 3). Pinjaman menyimpan bunga dan biaya admin yang berlaku saat diajukan, sehingga perubahan aturan tidak mengubah pinjaman yang sudah ada.

## 2. Siapa melakukan apa

| Peran | Yang dapat dilakukan |
|---|---|
| **Anggota** (aplikasi anggota) | Melihat simpanan dan riwayatnya, melihat plafon, simulasi pinjaman, mengajukan pinjaman, memantau pinjaman dan jadwal angsuran |
| **Admin** | Semua di atas untuk seluruh anggota; mencatat setoran sukarela; mengoreksi salah catat; menyetujui/menolak dan mencatat pencairan; menerima angsuran tunai dan pelunasan; menjalankan potong gaji bulanan; impor data dari sistem lama |
| **Kasir** | Tidak ada akses |
| **Bagian keuangan instansi** (di luar sistem) | Menerima daftar potongan, memotong gaji, mengirim berkas realisasi dan dana ke koperasi |

## 3. Aturan dan angka bawaan

Angka di bawah adalah nilai awal dari prototype yang disetujui pengurus. Semuanya dapat diubah di server lewat `.env` (lihat bagian 9).

| Aturan | Nilai bawaan | Variabel |
|---|---|---|
| Simpanan pokok (sekali, saat mendaftar) | Rp 100.000 | `SAVINGS_PRINCIPAL_AMOUNT` |
| Simpanan wajib per bulan | Rp 50.000 | `SAVINGS_MANDATORY_MONTHLY` |
| Bunga pinjaman | 1% per bulan, flat dari pokok | `LOAN_INTEREST_RATE_BP` (100 = 1%) |
| Biaya admin | 1% dari pokok, dipotong saat pencairan | `LOAN_ADMIN_FEE_BP` |
| Pilihan tenor | 6, 12, 18, 24, 36 bulan | `LOAN_TENORS` |
| Pinjaman minimum | Rp 500.000 | `LOAN_MIN_AMOUNT` |
| Plafon dasar (setiap anggota aktif, berapa pun simpanannya) | Rp 500.000; tidak pernah kurang dari pinjaman minimum | `LOAN_PLAFON_BASE` |
| Plafon | Yang lebih besar antara plafon dasar dan 5 × total simpanan (dibulatkan ke bawah ke Rp 100.000), maksimal Rp 25.000.000 | `LOAN_PLAFON_MULTIPLIER`, `LOAN_PLAFON_MAX`, `LOAN_PLAFON_ROUNDING` |
| Pembulatan pokok angsuran | ke atas ke Rp 100; selisih di angsuran terakhir | `LOAN_PRINCIPAL_ROUNDING` |
| Bunga yang ditagih saat pelunasan dipercepat | 1 bulan berikutnya | `LOAN_EARLY_PAYOFF_INTEREST_MONTHS` |
| Periode potong gaji pertama | bulan berjalan saat posting pertama | `SAVINGS_LOAN_POSTING_START` |

**Simpanan bukan syarat mengajukan pinjaman** (keputusan pengurus 2026-12-21). Semua anggota aktif boleh mengajukan, termasuk anggota baru yang simpanannya baru Rp 50.000 atau Rp 0. Pengurus menilai layak atau tidaknya saat meninjau pengajuan. Simpanan hanya menentukan besar plafon:

| Total simpanan | 5 × simpanan | Plafon |
|---|---|---|
| Rp 0 | Rp 0 | Rp 500.000 (plafon dasar) |
| Rp 50.000 | Rp 200.000 (dibulatkan dari 250.000) | Rp 500.000 (plafon dasar) |
| Rp 1.000.000 | Rp 5.000.000 | Rp 5.000.000 |
| Rp 10.000.000 | Rp 50.000.000 | Rp 25.000.000 (maksimal) |

Bila pengurus ingin semua anggota boleh meminjam sampai batas maksimal berapa pun simpanannya, cukup isi `LOAN_PLAFON_BASE` sama dengan `LOAN_PLAFON_MAX`.

### Contoh perhitungan

Anggota dengan total simpanan Rp 1.000.000 → plafon Rp 5.000.000. Ia meminjam Rp 5.000.000 untuk 12 bulan:

| Komponen | Hitungan | Nilai |
|---|---|---|
| Bunga per bulan | 1% × 5.000.000 | Rp 50.000 |
| Pokok per bulan | 5.000.000 ÷ 12 = 416.666,67 → dibulatkan ke atas | Rp 416.700 |
| Angsuran bulan 1–11 | 416.700 + 50.000 | Rp 466.700 |
| Pokok bulan ke-12 | 5.000.000 − 11 × 416.700 | Rp 416.300 |
| Angsuran bulan ke-12 | 416.300 + 50.000 | Rp 466.300 |
| Total bunga | 12 × 50.000 | Rp 600.000 |
| Biaya admin | 1% × 5.000.000 | Rp 50.000 |
| **Diterima anggota** | 5.000.000 − 50.000 | **Rp 4.950.000** |

Aplikasi menampilkan hitungan yang sama lewat simulasi sebelum anggota mengajukan.

## 4. Simpanan

Tiga jenis simpanan, masing-masing dengan saldo sendiri:

| Jenis | Masuk lewat | Keterangan |
|---|---|---|
| **Pokok** | Otomatis saat admin mendaftarkan anggota baru | Sekali seumur keanggotaan. Anggota lama mendapatkannya lewat impor saldo awal |
| **Wajib** | Posting potong gaji bulanan (bagian 6) | Hanya anggota aktif |
| **Sukarela** | Setoran tunai di kantor koperasi, dicatat admin | Nominal bebas |

Alur setoran sukarela:
1. Anggota menyetor tunai ke admin.
2. Admin membuka detail anggota → tab Simpan Pinjam → **Setor sukarela**, mengisi nominal dan catatan.
3. Simpanan sukarela anggota bertambah, terlihat langsung di aplikasi anggota.

**Koreksi salah catat:** admin memilih baris setoran yang salah lalu **Batalkan** dengan alasan. Sistem membuat baris pembalik untuk baris itu (sekali saja per baris), dan tercatat di audit log. Koreksi ditolak bila membuat simpanan menjadi negatif. Ini bukan penarikan.

## 5. Pinjaman

### 5.1 Status pinjaman

```
diajukan ──(admin setujui + catat pencairan)──▶ aktif ──(semua angsuran lunas / pelunasan)──▶ lunas
    │
    └──(admin tolak + alasan)──▶ ditolak
```

Di API statusnya `submitted`, `active`, `paid_off`, `rejected`.

### 5.2 Pengajuan (anggota)

1. Anggota membuka **Simpan Pinjam → Ajukan**. Aplikasi menampilkan plafon dan kelayakan. Anggota baru tanpa simpanan tetap boleh mengajukan, sampai sebesar plafon dasar.
2. Anggota mengisi nominal, memilih tenor, dan menulis keperluan. Simulasi angsuran tampil sebelum dikirim.
3. Sistem memeriksa:
   - anggota aktif;
   - tidak ada pengajuan yang masih menunggu dan tidak ada pinjaman yang masih berjalan (**satu pinjaman per anggota**);
   - nominal antara pinjaman minimum dan plafon; tenor termasuk pilihan yang tersedia; nominal dapat dibagi ke tenor.

   Besar simpanan tidak diperiksa selain untuk menghitung plafon.
4. Pengajuan tersimpan dengan status **diajukan**, beserta nomor `PJM-YYMM-NNN`. Bunga dan biaya admin saat itu ikut disimpan.

### 5.3 Persetujuan dan pencairan (admin)

1. Admin membuka daftar pinjaman berstatus diajukan, memeriksa pengajuan dan simpanan anggota.
2. **Tolak**: wajib alasan → status ditolak. Anggota dapat mengajukan lagi.
3. **Setujui**: admin mengirim uang di luar sistem, lalu mencatat metode (transfer/tunai) dan nomor referensi. Status menjadi **aktif**, dan jadwal angsuran dibuat.
   - Anggota yang sudah nonaktif tidak dapat dicairkan.
   - Jumlah yang diterima anggota = pokok − biaya admin.
4. **Angsuran pertama**: bulan berjalan, kecuali daftar potongan gaji bulan itu sudah dibuat (sudah dikirim ke keuangan) — maka mulai bulan berikutnya.

### 5.4 Pembayaran angsuran

| Cara | Siapa | Keterangan |
|---|---|---|
| **Potong gaji** (utama) | Bagian keuangan, diposting admin | Bagian 6 |
| **Tunai** | Admin | Selalu melunasi angsuran tertua yang belum dibayar, satu angsuran per pencatatan |
| **Pelunasan dipercepat** | Admin | Bagian 5.5 |

Angsuran yang periodenya sudah lewat, atau gagal dipotong gaji, menjadi **tunggakan**. Tunggakan tidak ikut dipotong gaji bulan berikutnya; anggota membayarnya **tunai** ke admin. Tidak ada denda keterlambatan.

Setelah angsuran terakhir dibayar, pinjaman otomatis **lunas** dan anggota dapat mengajukan pinjaman baru.

### 5.5 Pelunasan dipercepat

Jumlah yang harus dibayar:

> sisa pokok + bunga angsuran yang menunggak + bunga 1 angsuran berikutnya (bulan berjalan)

Bunga bulan-bulan sesudahnya tidak ditagih. Admin melihat rinciannya di layar pinjaman, menerima uang, lalu mencatat pelunasan; pinjaman langsung lunas. Bila rincian berubah sebelum dicatat (mis. ada angsuran yang baru terposting), sistem menolak dan admin memuat ulang rinciannya.

## 6. Potong gaji simpan pinjam (bulanan)

Setiap bulan simpanan wajib dan angsuran dipotong dari gaji anggota oleh bagian keuangan instansi. Periode diproses **berurutan**, satu kali per bulan.

| Langkah | Yang dilakukan admin | Hasil |
|---|---|---|
| 1. Buat daftar potongan | Membuat daftar untuk periode berikutnya, lalu mengunduh CSV | Berkas untuk bagian keuangan: `periode, no_anggota, nama, unit_kerja, simpanan_wajib, angsuran, kredit_belanja, total_potong` |
| 2. Kirim ke keuangan | (di luar sistem) | Keuangan memotong gaji |
| 3. Unggah realisasi | Mengunggah CSV dari keuangan: `periode, no_anggota, terpotong`, opsional `nama, total_potong, keterangan` | Sistem mencocokkan per anggota |
| 4. Periksa rekonsiliasi | Melihat hasil per anggota dan baris bermasalah; mengunduh `follow-up.csv` untuk diklarifikasi | Belum ada yang tercatat |
| 5. Posting | Mengisi total kontrol (total kolom `terpotong` dari keuangan) lalu posting | Simpanan wajib dan angsuran tercatat; periode terkunci |

**Isi daftar potongan:**
- simpanan wajib untuk setiap anggota aktif;
- angsuran bulan itu dari setiap pinjaman berjalan yang belum dibayar (termasuk anggota nonaktif yang masih punya pinjaman, tetapi tanpa simpanan wajib);
- angsuran kredit belanja bulan itu dari setiap kredit berjalan yang belum dibayar (`docs/RENCANA-KREDIT-BELANJA.md`), juga untuk anggota nonaktif;
- tunggakan bulan sebelumnya **tidak** ikut.

Daftar disimpan apa adanya saat dibuat; realisasi dicocokkan dengan daftar itu. Membuat ulang daftar membatalkan daftar lama yang belum diposting.

**Hasil pencocokan per anggota:**

| Hasil | Kondisi | Yang dicatat saat posting |
|---|---|---|
| Penuh | terpotong = tagihan | Simpanan wajib + semua angsuran |
| Sebagian | simpanan wajib ≤ terpotong < tagihan | Simpanan wajib dulu, lalu angsuran pinjaman utuh satu per satu, lalu angsuran kredit belanja utuh satu per satu; angsuran yang tidak tertutup **gagal potong** |
| Gagal | terpotong 0 | Tidak ada; angsuran gagal potong |
| Tidak ada di berkas | anggota tidak muncul | Dianggap terpotong 0 |
| Tidak cocok | terpotong < simpanan wajib, atau > tagihan | Tidak ada; seluruh nominal menjadi dana belum teralokasi |

Baris berkas yang bermasalah (nomor anggota tidak dikenal, baris ganda, periode berbeda, nominal tidak valid) juga menjadi **dana belum teralokasi**. Dana ini tidak dicatat di mana pun; admin mengklarifikasinya ke keuangan memakai `follow-up.csv`.

**Pengaman:**
- Posting ditolak bila total kontrol berbeda dengan total berkas.
- Satu periode hanya dapat diposting sekali; posting yang terkirim dua kali tidak menggandakan catatan.
- Bila ada angsuran yang dibayar tunai setelah realisasi diunggah, posting ditolak dan admin mengunggah ulang realisasi.
- Posting tidak dapat dibatalkan. Koreksi simpanan lewat pembatalan baris (bagian 4); angsuran yang gagal potong dibayar tunai.

## 7. Migrasi dari sistem lama

Dilakukan sekali sebelum go-live, setelah data anggota diimpor. Keduanya memakai alur **unggah → pratinjau → commit** dengan total kontrol, dan tidak dapat diimpor dua kali.

**Simpanan awal** — satu baris per anggota:

| Kolom | Keterangan |
|---|---|
| `no_anggota` | Anggota harus sudah ada |
| `pokok`, `wajib`, `sukarela` | Saldo tiap jenis per tanggal cut-off; 0 dilewati |
| `tanggal_cutoff` | Tanggal saldo di sistem lama |

Total kontrol = total semua simpanan di berkas.

**Pinjaman berjalan** — satu baris per pinjaman yang belum lunas:

| Kolom | Keterangan |
|---|---|
| `no_anggota` | Boleh anggota nonaktif |
| `nominal`, `tenor`, `bunga_persen` | Data pinjaman asli; bunga boleh ditulis `1`, `1,5`, atau `1.25%` |
| `periode_angsuran_pertama` | Bulan angsuran ke-1 |
| `angsuran_terbayar` | Jumlah angsuran yang sudah dibayar (harus < tenor) |
| `sisa_pokok` | Sisa pokok per cut-off |
| `tanggal_cair` | Tanggal pencairan |
| `no_pinjaman_lama`, `keperluan` | Opsional |

Total kontrol = total sisa pokok. Sistem menyusun ulang jadwal angsuran dengan rumus yang sama sehingga sisa pokok persis sama dengan berkas. Biaya admin pinjaman lama dicatat 0 karena sudah dipotong di sistem lama.

## 8. Laporan dan pemeriksaan

- **Ringkasan simpan pinjam** (admin): total simpanan per jenis, jumlah pinjaman berjalan, sisa pokok, tagihan bulan berjalan, tunggakan, pengajuan menunggu, dan status posting potong gaji.
- **Daftar simpanan** per anggota beserta plafon, dan **daftar pinjaman** dengan filter status dan tunggakan.
- **Pemeriksaan ledger** (server): `php artisan savings-loan:check` memastikan saldo simpanan dan pembayaran pinjaman sama dengan buku mutasinya. Jalankan setelah migrasi dan setelah restore backup.

## 9. Langkah agar simpan pinjam aktif di tahap 1

1. **Pengurus mengonfirmasi angka aturan** di bagian 3 dan keputusan di bagian 10. Admin server mengisi `.env` produksi sesuai keputusan.
2. **Isi `SAVINGS_LOAN_POSTING_START`** dengan bulan potong gaji simpan pinjam pertama di sistem baru (format `YYYY-MM`), agar tidak bentrok dengan bulan yang masih diproses di sistem lama.
3. **Siapkan berkas migrasi** simpanan awal dan pinjaman berjalan per tanggal cut-off yang sama, beserta total kontrolnya dari sistem lama.
4. **Urutan migrasi**: impor anggota → impor simpanan awal → impor pinjaman berjalan → impor kredit belanja lama (`/imports/opening-store-credits`, README bagian Kredit belanja) → `php artisan savings-loan:check`.
5. **Frontend menyelesaikan milestone F9** (spec frontend §8.7 dan §11): layar simpan pinjam di prototype saat ini **masih memakai data demo** dan belum tersambung ke API. F9 menyambungkan layar ke endpoint di lampiran, menghapus mode **tarik** simpanan, mengambil semua hitungan (simulasi, plafon, jadwal, rekonsiliasi) dari server, dan menambahkan isian total kontrol saat posting potong gaji. Simpan pinjam baru boleh dibuka untuk pengguna setelah F9 selesai.
6. **Sepakati dengan bagian keuangan** format berkas daftar potongan dan realisasi (bagian 6). Bila keuangan menginginkan satu berkas gabungan dengan top-up saldo belanja, perlu dibahas dulu karena saat ini keduanya terpisah.
7. **Uji coba satu periode** di server staging dengan data nyata yang disamarkan sebelum posting pertama di produksi.

## 10. Keputusan yang perlu dikonfirmasi pengurus

| # | Hal | Yang berlaku sekarang |
|---|---|---|
| 1 | Angka aturan (simpanan pokok/wajib, bunga, biaya admin, tenor, minimum, plafon) | Nilai bawaan di bagian 3 |
| 2 | Rumus pelunasan dipercepat | Sisa pokok + bunga menunggak + bunga 1 bulan berikutnya |
| 3 | Anggota yang keluar: pengembalian simpanan dan pelunasan pinjaman | Belum diatur; simpanan tidak dapat ditarik lewat sistem |
| 4 | Tunggakan: ikut dipotong gaji bulan berikutnya atau dibayar tunai | Dibayar tunai; tidak ada denda |
| 5 | Satu pinjaman aktif per anggota | Ya |
| 6 | Plafon diperiksa saat pengajuan saja (admin tetap memutuskan) | Ya |
| 7 | Anggota nonaktif yang masih punya pinjaman tetap dipotong angsurannya | Ya, tanpa simpanan wajib |
| 8 | Anggota memasukkan PIN saat mengajukan pinjaman (prototype memintanya) | Tanpa PIN; pengajuan belum menggerakkan uang dan admin yang menyetujui |
| 9 | Besar plafon dasar untuk anggota baru (simpanan bukan syarat, diputuskan 2026-12-21) | Rp 500.000, sama dengan pinjaman minimum; dapat diubah lewat `LOAN_PLAFON_BASE` |

Perubahan angka (no. 1 dan 9) cukup lewat konfigurasi. Perubahan aturan lain (no. 2–8) memerlukan pengerjaan tambahan dan dibahas per butir.

---

## Lampiran — Endpoint API

Semua di bawah prefix `/api/v1`. Rincian bentuk data di `openapi.json`. Endpoint yang mencatat uang wajib header `Idempotency-Key`.

**Semua pengguna yang masuk**

| Metode | Endpoint | Kegunaan |
|---|---|---|
| GET | `/loan-rules` | Aturan yang berlaku |
| GET | `/loan-simulation?amount=&tenor=` | Simulasi angsuran |

**Anggota**

| Metode | Endpoint | Kegunaan |
|---|---|---|
| GET | `/me/savings` | Saldo per jenis, total, plafon, kelayakan pinjam |
| GET | `/me/savings/transactions` | Riwayat simpanan |
| GET | `/me/loans`, `/me/loans/{loan}` | Pinjaman, jadwal, dan pembayaran |
| POST | `/me/loans` | Ajukan pinjaman (`Idempotency-Key`) |

**Admin — simpanan dan pinjaman**

| Metode | Endpoint | Kegunaan |
|---|---|---|
| GET | `/savings-loans/summary` | Ringkasan |
| GET | `/savings` | Daftar simpanan per anggota |
| GET | `/members/{member}/savings`, `.../savings/transactions` | Simpanan satu anggota |
| POST | `/members/{member}/savings/sukarela` | Setoran sukarela (`Idempotency-Key`); mendapat nomor bukti `SKR-YYYYMMDD-NNNN` |
| POST | `/savings-transactions/{id}/reverse` | Koreksi salah catat |
| GET | `/loans`, `/loans/{loan}` | Daftar dan detail pinjaman; filter `status`, `overdue`, `decided_from`, urutan `-overdue_amount` (tunggakan terbanyak) |
| POST | `/loans/{loan}/approve`, `/loans/{loan}/reject` | Setujui (catat pencairan) / tolak |
| POST | `/loans/{loan}/installments/pay` | Angsuran tunai (`Idempotency-Key`) |
| GET | `/loans/{loan}/payoff-quote` | Rincian pelunasan dipercepat |
| POST | `/loans/{loan}/payoff` | Catat pelunasan (`Idempotency-Key`) |

**Admin — potong gaji simpan pinjam**

| Metode | Endpoint | Kegunaan |
|---|---|---|
| GET | `/savings-loan-postings/next` | Periode berikutnya |
| GET | `/savings-loan-postings`, `/savings-loan-postings/{id}` | Riwayat dan ringkasan |
| POST | `/savings-loan-postings` | Buat daftar potongan |
| GET | `.../{id}/deduction-list.csv` | Unduh daftar potongan |
| POST | `.../{id}/realization` | Unggah realisasi |
| GET | `.../{id}/items`, `.../{id}/issues`, `.../{id}/follow-up.csv` | Hasil rekonsiliasi |
| POST | `.../{id}/post` | Posting (`Idempotency-Key`) |
| POST | `.../{id}/cancel` | Batalkan daftar yang belum diposting |

**Admin — migrasi**

| Metode | Endpoint | Kegunaan |
|---|---|---|
| POST | `/imports/opening-savings` | Impor simpanan awal |
| POST | `/imports/opening-loans` | Impor pinjaman berjalan |
| POST | `/imports/opening-store-credits` | Impor kredit belanja yang masih berjalan di PUSKOPAD |

**Kode error khusus simpan pinjam:** `LOAN_NOT_ELIGIBLE`, `LOAN_INVALID_STATUS`, `SAVINGS_ALREADY_REVERSED`, `SAVINGS_INSUFFICIENT`, `PERIOD_NOT_OPEN`, `PERIOD_ALREADY_POSTED`, serta kode umum `MEMBER_INACTIVE`, `PAYMENT_TOTAL_MISMATCH`, `RECONCILIATION_MISMATCH`, `IMPORT_STALE`, `IMPORT_ALREADY_COMMITTED`, `IDEMPOTENCY_KEY_REUSED`.
