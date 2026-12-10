# Asumsi

Asumsi berikut diambil karena belum ada jawaban. Semuanya dapat diubah dengan cepat.

## Identitas
- **Nama koperasi:** "Koperasi Soepraoen", dari pengguna. Nama ada di `src/config.ts`.
- **Prefiks nomor anggota:** `SPR-0001` dan seterusnya. Prefiks `KSP` tidak dipakai karena mudah dikira singkatan "Koperasi Simpan Pinjam".
- **Logo:** logo sementara berbentuk rumah dan tunas, dibuat sendiri, bukan logo resmi. Logo resmi bisa ditambahkan bila sudah tersedia.
- **Warna:** hijau hutan `#1F5F4A` sebagai warna utama, krem/pasir sebagai netral, dan kuning madu `#E3A82B` sebagai aksen. Semua token warna ada di `src/styles/main.css` (`@theme`).
- **Huruf:** Plus Jakarta Sans dari Google Fonts. Bila tidak ada internet, tampilan memakai huruf sistem.

## Konteks client
- **Unit kerja anggota:** diasumsikan lingkungan **rumah sakit** (IGD, Rawat Inap, Farmasi, Laboratorium, dan sebagainya), karena nama "Soepraoen" lazim dikaitkan dengan rumah sakit. Bila salah, cukup ubah daftar unit di `src/mock/members.ts`.
- **Kata-kata di layar:** tidak memakai nama, logo, atau atribut resmi institusi mana pun.

## Data dummy
- Data dibuat dengan *seed* tetap, jadi isinya sama setiap kali "Reset data demo". Tanggal dihitung relatif terhadap hari ini supaya data selalu tampak baru.
- **Periode potong gaji:** dua bulan sebelumnya sudah diproses. **Periode bulan berjalan sengaja belum diproses** agar alur impor top-up dapat didemokan di Tahap 3.
- **Contoh CSV gaji:** 30 baris dengan 4 baris bermasalah, yaitu nomor anggota tidak dikenal, nominal tidak valid, baris ganda, dan anggota nonaktif. Kolomnya: `periode, no_anggota, nama, unit_kerja, nominal_potong`. Format ini rancangan sendiri, bukan format dari bagian keuangan client.
- **Jam buka toko:** 07.00–20.00 setiap hari, lebih sepi di akhir pekan dan lebih ramai di awal bulan setelah gajian.
- **Harga produk:** perkiraan wajar akhir 2026. Nama produk generik, tanpa merek.

## Akun demo (tanpa keamanan nyata)
| Bagian | Masuk |
|---|---|
| Kasir | Pilih nama kasir, PIN `1234` |
| Admin | `admin` / `demo123` |
| Anggota | `SPR-0003` (Dewi Lestari) / `demo123`. Semua anggota aktif memakai kata sandi yang sama |
| PIN saldo anggota | `123456` (dapat diubah di Profil aplikasi anggota; Reset mengembalikannya) |
| PIN otorisasi admin (void/retur) | `9999` |

Panel demo masuk otomatis tanpa halaman login: kasir Rani, admin Hartini, anggota Dewi.

## Kasir (Tahap 2)
- **Shift:** satu shift terbuka per kasir. Transaksi yang ditahan dibuang saat shift ditutup, dan kasir diberi peringatan sebelumnya.
- **Kas seharusnya** = kas awal + penjualan tunai. Kembalian tidak dihitung karena yang dicatat adalah nominal bersih.
- **Pembayaran split** hanya untuk saldo + tunai atau saldo + QRIS, sesuai spesifikasi. Saldo selalu dibayar lebih dulu. **Jumlah saldo yang dipakai dapat diubah** (default: sebanyak mungkin), supaya anggota bisa menyisakan saldo.
- **Void/retur** membatalkan seluruh transaksi: stok dikembalikan, dan saldo dikembalikan bila transaksi memakai saldo. Retur sebagian belum dibuat.
- **Diskon** berlaku per transaksi (nominal atau persen), bukan per barang.
- **Simulasi scan** mengambil barcode contoh (barang favorit) secara bergiliran agar hasilnya dapat ditebak saat demo. **Simulasi scan kartu** selalu memilih anggota demo Dewi Lestari.
- **Pesanan online** dapat diproses kasir dari tombol "Pesanan online": siapkan, tandai siap, lalu serahkan. Pesanan "bayar di toko" dimuat ke keranjang kasir untuk dibayar. Pengurus dapat melakukan hal yang sama dari halaman Pesanan Online di Admin.

## Aplikasi anggota (Tahap 2)
- **Pengambilan:** hanya "ambil di toko". Pengantaran di luar cakupan.
- **Stok** dipotong saat pesanan dibuat dan dikembalikan bila pesanan dibatalkan.
- **Pembatalan** oleh anggota hanya bisa dilakukan sebelum pesanan disiapkan. Pesanan yang sudah dibayar QRIS tidak dapat dibatalkan dari aplikasi, karena pengembalian dana QRIS di luar cakupan.
- **Kode ambil** diturunkan dari nomor pesanan, bukan acak, agar demo dapat diulang.
- **Data dummy:** anggota demo (Dewi) tidak ikut transaksi acak "hari ini", sehingga saldonya sama sepanjang hari dan skenario demo konsisten.

## Admin (Tahap 3)
- **Penjualan dihitung saat dibayar.** Pesanan online masuk ke "Penjualan hari ini" ketika dibayar (saldo/QRIS), bukan ketika diserahkan. Transaksi void tidak dihitung.
- **Grafik penjualan:** kolom per hari untuk 7/30 hari terakhir, dengan tooltip dan pilihan "Lihat tabel". Warna grafik `#1F8A5F` dipilih karena hijau utama terlalu pudar (terbaca abu-abu) menurut validasi palet.
- **Produk terlaris:** diurutkan menurut nilai penjualan 30 hari.
- **Form anggota:**
  - Nomor anggota dibuat otomatis (nomor terakhir + 1).
  - Validasi: nama minimal 3 huruf tanpa angka, unit kerja wajib (dipilih dari unit yang ada), No. HP mulai 08 dan 10–13 digit, potong gaji kelipatan Rp 1.000 dengan maksimal Rp 2.000.000.
- **Anggota nonaktif:**
  - Tidak dapat dipilih di kasir, tidak dapat masuk ke aplikasi, dan ditandai bermasalah di impor potong gaji.
  - Saldonya tetap tersimpan. Menghapus anggota tidak disediakan.
- **Top-up tunai:** minimal Rp 10.000 dan maksimal Rp 2.000.000 per transaksi, kelipatan Rp 1.000. Tercatat di mutasi dengan nomor `TUN-…`.
- **Top-up potong gaji:**
  - Pilihan periode: 2 bulan lalu, bulan lalu, bulan berjalan, dan bulan depan.
  - Baris bermasalah (nomor tidak dikenal, nominal tidak valid, baris ganda, anggota nonaktif, periode berbeda) tidak ikut diproses dan dapat diunduh sebagai CSV.
  - Rekonsiliasi membandingkan **dana diterima** dengan kredit saldo + nominal baris bermasalah. Dana diterima terisi otomatis dari total berkas (simulasi mutasi rekening). Konfirmasi ditolak bila dana diterima lebih kecil dari kredit saldo.
  - Setelah dikonfirmasi, periode terkunci.
- **Laporan:**
  - Rentang Hari ini / 7 hari / 30 hari / Bulan ini.
  - Rincian per hari, per metode bayar, dan per kasir (pesanan online dihitung sebagai "kasir" tersendiri).
  - Ekspor CSV berformat koma, UTF-8, dengan waktu WIB.
- **Produk:** tambah/ubah dengan validasi (barcode 8–13 digit dan unik, harga minimal Rp 100). Hapus produk tidak disediakan.
- **File tidak terpakai:** `src/views/ComingSoon.vue` (penanda "dibangun di tahap berikutnya") sudah tidak dipakai dan dapat dihapus.

## Teknis
- **Tailwind CSS v4** dipasang dengan plugin Vite resmi (`@tailwindcss/vite`), bagian dari paket Tailwind sendiri. Tidak ada dependensi lain di luar daftar spesifikasi.
- **Rute memakai hash** (`/#/pos`) agar dapat dideploy ke hosting statis mana pun tanpa pengaturan *rewrite*.
- **Ikon** digambar sendiri (`UiIcon.vue`), tanpa pustaka ikon.
- **`vite-plugin-pwa`** dipasang di Tahap 2. `npm audit` melaporkan 4 temuan tingkat *moderate* pada dependensi build-nya (workbox/minimatch). Temuan ini hanya dipakai saat build dan tidak ikut ke aplikasi. Perbaikan otomatisnya menurunkan versi plugin secara *breaking*, jadi dibiarkan.
- **Ikon PWA** (192, 512, maskable, apple-touch) dibuat dari logo sementara.
- **Struktur data versi 2:** data demo lama di peramban otomatis diganti dengan data baru.
- **Sinkronisasi data antarbagian:** dalam satu tab langsung terlihat. Antar-tab dalam peramban yang sama terlihat lewat event `storage`. Antarperangkat tidak didukung, sesuai spesifikasi.

## Redesain "hijau tua + emas" (setelah Tahap 3)
- **Arah visual:** hijau tua `#16463A` sebagai warna utama, emas `#B08D4C` sebagai aksen tipis (indikator menu aktif, garis, bingkai kartu saldo), latar gading kehijauan `#F4F4EE`, teks arang `#1B1D19`. Semua pasangan teks/latar dicek kontrasnya ≥ WCAG AA. Emas tidak dipakai untuk teks kecil di atas putih (kontras kurang); untuk teks kecil dipakai `honey-700`.
- **Penyimpangan yang disetujui:** spesifikasi bagian 8 meminta "satu keluarga tipografi". Atas persetujuan pengguna, judul halaman dan angka besar memakai serif **Fraunces**, sedangkan teks, tabel, dan form tetap **Plus Jakarta Sans**. Angka total di layar Kasir tetap sans agar mudah dibaca dari jarak jauh.
- **Huruf disimpan di proyek** (`public/fonts`, lisensi SIL OFL 1.1) dan tidak lagi dimuat dari Google Fonts, sehingga tampilan tetap sama tanpa internet dan saat PWA dibuka offline.
- **Kepala tabel** memakai huruf biasa (bukan kapital), nomor anggota dan transaksi memakai angka sejajar (bukan huruf monospace), dan semua tab/filter memakai satu komponen (`UiSegmented`).
- **Logo sementara** diperhalus: bingkai emas tipis, rumah bergaris, dan tunas emas. Logo ini tetap bukan logo resmi.
- **Kasir:** header hijau tua; panel total di kanan bawah menjadi area paling kontras (hijau tua, angka putih besar, tombol **Bayar** emas). Langkah pembayaran ditampilkan sebagai urutan **Metode → Detail → Lunas**. Sisa tagihan ditonjolkan dalam kartu hijau tua.
- **Aplikasi anggota:** kartu anggota dan saldo digabung menjadi satu kartu premium (hijau tua, bingkai emas); kode QR dibuka dari ikon di kartu. Navigasi bawah diberi penanda emas. Ikon PWA dan warna tema/latar pembuka diperbarui.
- **Panel demo** di HP pada bagian Anggota dinaikkan agar tidak menutupi bilah keranjang; notifikasi (toast) dipindah ke bawah header agar tidak menutupi menu.

## Bayar saldo dengan kode QR (permintaan setelah redesain)
- **Mengganti spesifikasi 5A dan skenario 2** atas permintaan pengguna: kasir tidak lagi memilih anggota dan tidak meminta PIN. Anggota membayar dengan saldo lewat menu **Bayar** di aplikasi, mirip QRIS:
  - **Tunjukkan kode:** anggota memasukkan PIN, lalu kode bayar (QR + 12 digit) tampil. Berlaku **60 detik**, **sekali pakai**; membuat kode baru membatalkan kode lama. Kasir memindainya (atau mengetik 12 digit) di tab **Saldo anggota**.
  - **Scan QR kasir:** kasir memilih **Tampilkan QR tagihan** (berlaku 5 menit); anggota memindai, memeriksa nominal, lalu mengonfirmasi dengan PIN. Dialog kasir otomatis menerima pembayaran.
- **Nominal saldo** yang dipakai = saldo anggota atau sisa tagihan, mana yang lebih kecil. Bila saldo kurang, sisa dibayar tunai/QRIS (split tetap berlaku). Jumlah saldo tidak lagi dapat diubah manual oleh kasir.
- **Saldo terpotong saat transaksi diselesaikan kasir.** Bila kasir menutup dialog sebelum lunas, kode/QR yang sedang dipakai dibatalkan dan saldo tidak terpotong; aplikasi menampilkan "Pembayaran dibatalkan kasir".
- **Pesanan online "bayar di toko":** kode yang dipindai harus milik anggota pemesan.
- **Tombol "Pilih anggota" (F3) dan dialognya dihapus** sesuai keputusan pengguna (tanpa cadangan manual). File `src/components/pos/MemberPickerDialog.vue` sudah tidak dipakai dan dapat dihapus.
- **Navigasi aplikasi anggota:** tombol **Bayar** menonjol di tengah; menu **Saldo** dikeluarkan dari navigasi bawah dan tetap dapat dibuka dari kartu beranda (**Riwayat**). Ikon QR kartu anggota di beranda diganti tombol **Bayar di kasir**.
- **Pemindaian disimulasikan:** kamera tidak dipakai (perlu dependensi baru yang dilarang spesifikasi). Kode QR tetap dummy. Simulasi antara kasir dan aplikasi berjalan antar-tab dalam satu peramban.
