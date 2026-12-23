# Pertanyaan untuk tim teknis PUSKOPAD

Koperasi RS Tk.II dr. Soepraoen sudah menyiapkan API untuk diambil datanya oleh sistem PUSKOPAD. Sistem PUSKOPAD yang memanggil; API ini hanya bisa dibaca, tidak bisa mengubah data koperasi. Jawaban di bawah kami perlukan sebelum akses diberikan.

## Data yang tersedia

| Kelompok | Isi |
|---|---|
| Anggota | NRP, ID Pelanggan USIPA, nama, pangkat, satker, status keanggotaan, telepon, tanggal masuk |
| Simpanan | saldo pokok, wajib, sukarela (saat ini atau per tanggal), Limit USIPA, dan mutasi |
| Pinjaman | pinjaman yang sudah cair, jadwal angsuran, tunggakan, pembayaran |
| Potongan gaji | daftar potongan per bulan dan realisasinya |
| Toko | rekap bulanan, belanja anggota, barang terjual, pembelian, opname, persediaan, transaksi |
| Kredit belanja | kredit, angsuran, tunggakan, pembayaran, limit |

Email, alamat, tempat/tanggal lahir, jenis kelamin, dan agama tidak disimpan di aplikasi koperasi, jadi tidak tersedia. Rincian barang yang dibeli tiap anggota juga tidak dikirim.

## Pertanyaan

| # | Pertanyaan | Jawaban |
|---|---|---|
| 1 | Siapa kontak teknis PUSKOPAD (nama, jabatan, telepon, email)? | |
| 2 | Apakah PUSKOPAD akan membuat program pemanggil API ini? Kapan perkiraan siap uji? | |
| 3 | Kelompok data mana yang akan dipakai, dan untuk keperluan apa? | |
| 4 | Seberapa sering data diambil (harian, mingguan, bulanan), dan pada jam berapa? | |
| 5 | Data ini akan masuk ke sistem apa (USIPA, laporan toko, atau lainnya)? | |
| 6 | Apakah NRP dan ID Pelanggan USIPA cukup untuk mencocokkan anggota? | |
| 7 | Bahasa pemrograman dan versinya? Contoh kami memakai PHP 7.4 ke atas. | |
| 8 | Alamat IP publik server yang akan memanggil API produksi? Harus tetap. | |
| 9 | Adakah data yang dibutuhkan tetapi belum ada di tabel di atas? | |
| 10 | Lewat saluran aman apa token diserahkan, dan siapa penerimanya? | |
| 11 | Siapa yang dihubungi bila terjadi gangguan atau token bocor? | |
| 12 | Di mana data anggota disimpan, dan siapa saja yang bisa membukanya? | |

## Langkah berikutnya

1. PUSKOPAD menjawab pertanyaan di atas.
2. Koperasi mengirim alamat server uji, token uji, `KONTRAK-INTEGRASI-PUSKOPAD.md`, `bridging-openapi.json`, dan contoh program `klien-bridging.php`. Server uji hanya berisi data fiktif dan bisa dipanggil dari IP mana pun.
3. PUSKOPAD menguji semua data yang akan dipakai.
4. Pengurus koperasi menyetujui secara tertulis pembagian data anggota.
5. Koperasi mendaftarkan IP server PUSKOPAD dan menyerahkan token produksi, hanya untuk kelompok data yang disepakati.
