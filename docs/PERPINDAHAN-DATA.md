# Perpindahan data dari sistem lama

Panduan memindahkan data koperasi ke aplikasi ini, per 31 Desember 2026, untuk dipakai mulai Januari 2027. Gladi dulu dengan berkas asli (§5), baru pemindahan sebenarnya (§6).

Contoh keenam berkas ada di `docs/contoh/perpindahan/`. Contoh itu diuji otomatis (`tests/Feature/MigrationRehearsalTest.php`), jadi susunannya pasti diterima.

## 1. Urutan impor

| # | Data | Berkas contoh | Butuh | Total kontrol |
|---|---|---|---|---|
| 1 | Produk dan stok awal | `1-produk.csv` | – | tidak ada; cocokkan nilai persediaan |
| 2 | Anggota | `2-anggota.csv` | master pangkat dan satker | tidak ada; cocokkan jumlah anggota |
| 3 | Saldo belanja | `3-saldo-awal.csv` | anggota | total `saldo` |
| 4 | Simpanan | `4-simpanan-awal.csv` | anggota | total pokok + wajib + sukarela |
| 5 | Pinjaman berjalan | `5-pinjaman-berjalan.csv` | anggota | total `sisa_pokok` |
| 6 | Kredit belanja berjalan | `6-kredit-belanja.csv` | anggota | total `sisa_pokok` |

Arti tiap kolom: README (produk, anggota, saldo, kredit) dan `SIMPAN-PINJAM.md` §7 (simpanan, pinjaman).

**Total kontrol diambil dari laporan sistem lama, bukan dari menjumlah berkas CSV.** Kalau diambil dari berkas yang sama, baris yang hilang tidak akan ketahuan.

## 2. Menyiapkan berkas di Excel

Kesalahan yang paling sering datang dari Excel, bukan dari datanya:

- **Format kolom `no_anggota`, `barcode`, `no_hp`, dan periode sebagai Teks sebelum diisi.** Excel hanya menyimpan 15 digit: NIP 18 digit berubah menjadi `…000`, nol di depan hilang, dan `2026-07` berubah menjadi `Jul-26`.
- Simpan sebagai CSV. Pemisah `;` maupun `,` diterima.
- **Jangan membuka lalu menyimpan ulang CSV yang sudah jadi di Excel.** Format Teks tidak ikut tersimpan di CSV. Perbaiki di berkas `.xlsx`, lalu simpan ulang sebagai CSV.
- Tanggal `31/12/2026` atau `2026-12-31`. Periode `2026-07` atau `07/2026`. Rupiah bulat, tanpa desimal.
- Paling banyak 5.000 baris dan 2 MB per berkas. Produk dan anggota boleh dipecah menjadi beberapa berkas. Saldo, simpanan, pinjaman, dan kredit juga boleh, dengan total kontrol per berkas.

Yang ditangkap sistem: NRP 18 digit berakhiran `000`, NRP ganda atau tidak dikenal, dan format yang salah. Yang **tidak** bisa ditangkap: NRP pendek yang kehilangan nol di depan di berkas anggota, tanggal dan bulan yang tertukar, dan nominal yang salah ketik tetapi totalnya kebetulan sama.

## 3. Hal yang perlu diputuskan pada data

- **Satu anggota hanya boleh punya satu pinjaman berjalan.** Anggota dengan dua pinjaman di sistem lama perlu keputusan pengurus sebelum diimpor.
- **Yang sudah lunas tidak diimpor.** Impor hanya menerima pinjaman dan kredit yang masih punya sisa pokok.
- **Angsuran Desember.** `angsuran_terbayar` dan `sisa_pokok` harus memakai posisi yang sama. Angsuran Desember yang belum dihitung terbayar langsung menjadi tunggakan pada Januari, dan tunggakan ditagih tunai, tidak lewat potong gaji.
- **Anggota yang sudah keluar** tetapi masih punya pinjaman tetap diimpor dengan `status` `nonaktif`.
- **Simpanan pokok:** jangan mendaftarkan anggota lama lewat layar "tambah anggota". Cara itu mencatat simpanan pokok baru, sehingga impor simpanannya ditolak.
- **Kredit tanpa `no_kredit_lama`** dikenali dari anggota, tanggal, nominal, dan tenor. Isi nomornya bila ada.

## 4. Sebelum mulai

- [ ] `.env`: `SAVINGS_LOAN_POSTING_START=2027-01`, dan angka simpan pinjam serta kredit belanja sudah disetujui pengurus. Jalankan `php8.3 artisan config:cache` sesudahnya.
- [ ] Master pangkat dan satker sudah sesuai (`php8.3 artisan db:seed`). Unit kerja, kategori, dan satuan dibuat otomatis dari berkas, jadi samakan ejaannya.
- [ ] Laporan total dari sistem lama per tanggal yang sama: jumlah anggota, nilai persediaan, total saldo, total simpanan per jenis, sisa pokok pinjaman, sisa pokok kredit.
- [ ] Orang yang mengimpor dan orang yang mencocokkan total adalah dua orang yang berbeda.

## 5. Gladi

**Jangan memakai instans dev untuk berkas asli.** Instans itu dibuka untuk PUSKOPAD dengan data fiktif. Lakukan di instans produksi selagi belum dipakai, lalu kosongkan kembali.

1. `php8.3 artisan backup:database`. Simpan berkas ini sebagai **titik kosong**.
2. Impor keenam berkas menurut §1: unggah, periksa pratinjau, unduh baris bermasalah, perbaiki di `.xlsx`, ulangi sampai bersih, lalu proses.
3. `php8.3 artisan migration:check`, lalu cocokkan hasilnya (§7).
4. Periksa paling sedikit 10 anggota satu per satu terhadap sistem lama. Pilih yang punya pinjaman, kredit, simpanan sukarela, dan yang nonaktif.
5. Catat lama pengerjaan dan semua perbaikan berkas.
6. Pulihkan titik kosong (`DEPLOYMENT.md` §9, "Restore ke production").

Tanggal cut-off tidak boleh di masa depan. Gladi sebelum 31 Desember memakai posisi dan tanggal hari gladi.

## 6. Pemindahan sebenarnya (31 Desember 2026, setelah toko tutup)

Impor sebaiknya selesai **pada 31 Desember, sebelum pukul 24.00 WIB**. Mutasi dicatat pada waktu impor, bukan pada `tanggal_cutoff`. Bila impor dilakukan pada Januari, laporan dan API bridging untuk posisi 31 Desember menampilkan simpanan 0.

1. Toko tutup, stok dihitung, sistem lama tidak lagi menerima transaksi.
2. Ambil berkas dan laporan total terakhir dari sistem lama.
3. `php8.3 artisan backup:database`.
4. Impor berurutan. **Buat backup lagi sebelum setiap impor nomor 3–6.**
5. `php8.3 artisan migration:check`, lalu pencocokan oleh orang kedua.
6. `php8.3 artisan backup:database`, dan salin backup itu ke luar server.
7. Sistem lama disimpan hanya untuk dibaca. Jangan dihapus.

Commit berjalan dalam satu permintaan dan bisa memakan belasan detik. Jangan menutup halaman. Bila koneksi putus, buka daftar impor: status `committed` berarti sudah masuk, `draft` berarti belum ada yang tersimpan.

Ukuran di komputer pengembangan: 3.000 produk 18 detik, 1.200 anggota 7 detik, 1.200 simpanan 9 detik, 600 pinjaman 17 detik, memori di bawah 90 MB.

## 7. Membaca `migration:check`

Perintah ini hanya membaca dan boleh dijalankan kapan saja. Kode keluarnya gagal hanya bila ada angka yang tidak cocok.

| Bagian | Yang dilakukan |
|---|---|
| Tabel impor | Semua yang bernominal harus `cocok`. `Draft` harus 0. `Baris dilewati` harus bisa dijelaskan |
| Stok awal | Bandingkan nilai beli dengan nilai persediaan sistem lama |
| Untuk dicocokkan | Jumlah anggota dan produk. "Tanpa simpanan sama sekali" biasanya berarti anggota terlewat di berkas simpanan |
| Angsuran berikutnya bukan bulan pertama | `menunggak`: pastikan memang menunggak. `dibayar di muka / belum mulai`: sering berarti periode atau jumlah angsuran di berkas keliru |
| Pemeriksaan ledger | Stok, saldo, simpanan, pinjaman, dan kredit harus cocok |

## 8. Bila ada yang salah

| Keadaan | Tindakan |
|---|---|
| Masih `draft` | Batalkan, perbaiki berkas, unggah ulang |
| Sudah diproses, **belum ada transaksi** | Pulihkan backup sebelum impor itu, perbaiki, impor ulang. Impor yang sudah diproses tidak bisa dibatalkan |
| Sudah diproses, **sudah ada transaksi** | Jangan memulihkan backup. Koreksi per anggota: saldo lewat penyesuaian, simpanan lewat pembatalan mutasi lalu setoran, stok lewat penyesuaian. Pinjaman dan kredit belum punya layar koreksi, jadi periksa paling teliti sebelum aplikasi dibuka |
| Berkas terunggah dua kali | Baris yang sudah masuk ditolak |

Untuk produk dan anggota, baris bermasalah boleh dilewati lalu diunggah lagi setelah diperbaiki.

## 9. Setelah pemindahan

- [ ] **Akun anggota.** Anggota hasil impor belum punya password dan belum bisa masuk. Terbitkan password sementara per unit kerja, cetak slipnya, dan serahkan tertutup langsung ke orangnya: siapa pun yang memegang slip yang belum dipakai bisa masuk dan membuat PIN saldo. Slip berlaku 30 hari. Setelah dua minggu, periksa siapa yang belum mengganti password.
- [ ] Musnahkan slip yang tidak terambil, lalu terbitkan ulang bila orangnya datang.
- [ ] Potong gaji Januari 2027: buat daftar potongan, lalu bandingkan dengan daftar Desember di sistem lama sebelum dikirim ke bagian keuangan.
- [ ] Jalankan `migration:check` sekali lagi setelah hari pertama.

## 10. Yang belum tersedia

- Layar unggah kredit belanja lama di frontend (API-nya sudah ada).
- Halaman penerbitan password massal dan slip cetaknya di frontend (API-nya sudah ada).
