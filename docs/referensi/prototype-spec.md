# PROMPT PROTOTYPE — Aplikasi Koperasi (Kasir, Manajemen Anggota, PWA Anggota)

> **Tujuan dokumen ini:** dipakai untuk meminta Claude membuat **prototype klik-able** yang akan ditunjukkan ke client sebagai gambaran awal, sebelum client memutuskan *deal* atau tidak. Ini **bukan** aplikasi produksi.
>
> **Cara pakai (Claude Code, disarankan):** buat repo kosong `koperasi-prototype`, simpan file ini sebagai `docs/spec.md`, buat `CLAUDE.md` berisi "Baca docs/spec.md sebelum mengerjakan apa pun", lalu kirim pesan pertama: *"Baca docs/spec.md. Jangan menulis kode dulu. Ajukan pertanyaan yang perlu (maksimal 6) dan usulkan rencana 3 tahap."*
>
> **Alternatif (chat biasa):** tempel seluruh isi file ini, lalu tambahkan: *"Buat sebagai satu file HTML mandiri (Mode B)."*

---

## 1. Peran dan tujuan

Kamu adalah product designer + frontend engineer senior. Buat **prototype yang terlihat dan terasa seperti produk jadi** untuk aplikasi koperasi (unit toko), supaya client yang bukan teknis bisa memahami alur kerjanya dalam 5-7 menit dan yakin proyek ini layak dilanjutkan.

Prioritas (urut): **(1) alur yang meyakinkan dan mudah dipahami, (2) tampilan profesional dan konsisten, (3) data dummy yang realistis, (4) kerapian kode.** Kode tidak akan dipakai ulang secara langsung, tetapi tetap harus bersih agar mudah diubah cepat saat client memberi masukan.

## 2. Yang dibuat: tiga bagian dalam satu prototype

| Bagian | Pengguna | Perangkat | Fokus |
|---|---|---|---|
| **A. Kasir (POS)** | Kasir | Tablet/laptop, landscape | Cepat, minim klik, siap scanner barcode |
| **B. Manajemen anggota (Admin)** | Pengurus/admin | Desktop | Data anggota, saldo, top-up potong gaji, ringkasan |
| **C. PWA Anggota** | Anggota koperasi | HP, portrait (dapat dipasang) | Kartu anggota, saldo, belanja, pesanan |

Ketiganya memakai **satu data dummy yang sama** sehingga tindakan di satu bagian terlihat di bagian lain (mis. kasir memotong saldo anggota → saldo di PWA anggota ikut berkurang; admin mengimpor top-up gaji → saldo bertambah).

### Di luar cakupan (jangan dibuat)
Backend sungguhan, database, autentikasi nyata, integrasi payment gateway, simpan pinjam, SHU, pembukuan, pengantaran, notifikasi push, mode offline kasir. Semua yang berhubungan dengan itu **disimulasikan** (lihat bagian 6).

## 3. Mode pengerjaan

**Mode A (default, Claude Code):**
- Vue 3 + TypeScript + Vite, Vue Router, Pinia, Tailwind CSS, `vite-plugin-pwa`. Satu proyek, tiga area rute: `/pos`, `/admin`, `/app`.
- Data dummy di `src/mock/` (TypeScript), disimpan di memori dan dipersistenkan ke `localStorage` agar tidak hilang saat halaman dimuat ulang. Sediakan tombol **Reset data demo**.
- Hasil akhir berupa **situs statis** yang bisa dideploy gratis (Netlify/Vercel/Cloudflare Pages/GitHub Pages) dan dibuka client lewat satu tautan. Sertakan panduan deploy singkat di README.
- Jangan menambah dependensi di luar daftar ini tanpa bertanya.

**Mode B (chat biasa):** satu file HTML mandiri (HTML + CSS + JS, tanpa build) dengan tiga area yang dipilih lewat Demo Bar. Boleh memakai Tailwind/Alpine lewat CDN. Cakupan sama; PWA diganti dengan tampilan bingkai HP dan catatan "akan menjadi PWA".

## 4. Panel demo (wajib)

Bar kecil melayang (dapat disembunyikan) di semua layar berisi:
- **Ganti peran/tampilan**: Kasir / Admin / Anggota (tanpa login saat presentasi; halaman login tetap ada untuk ditunjukkan)
- **Reset data demo**
- Penanda "**PROTOTYPE — data dummy**" yang jelas
- (Mode A, desktop) opsi **tampilan bingkai HP** untuk bagian C agar client bisa melihatnya di laptop

## 5. Layar dan alur

### A. Kasir (POS)

1. **Login kasir** (PIN/password dummy) → **Buka shift** (input kas awal).
2. **Layar transaksi** (layar utama; satu layar penuh tanpa perpindahan halaman):
   - Kolom scan/cari terfokus. Tombol **"Simulasi scan"** menambah barang acak dari daftar barcode contoh; mengetik barcode/nama + Enter juga bekerja.
   - Grid produk cepat (kategori + produk favorit) yang bisa disentuh.
   - Keranjang: ubah jumlah, hapus, diskon sederhana, subtotal/total, dan jumlah item.
   - **Pilih anggota** (cari nama/nomor; contoh scan kartu): menampilkan nama, foto/inisial, dan **saldo**.
   - **Tahan** dan **lanjutkan** transaksi.
   - Pintasan keyboard (F2 cari, F4 bayar, F8 tahan) dan daftar pintasan.
3. **Dialog pembayaran**: tunai (input uang + kembalian + tombol pecahan cepat), **QRIS** (tampilan QR dummy + tombol "Simulasikan pembayaran berhasil" + status menunggu → berhasil), **saldo anggota** (minta PIN; PIN demo `123456`; tampilkan pesan bila PIN salah atau saldo kurang). **Pembayaran split**: saldo + tunai atau saldo + QRIS, dengan sisa tagihan yang selalu terlihat.
4. **Struk**: pratinjau struk (58/80 mm) dan tombol cetak (`window.print()` dengan CSS cetak). Berisi nama koperasi, nomor struk, item, total, metode bayar, kembalian, sisa saldo.
5. **Riwayat transaksi hari ini** + **void/retur** (alasan + otorisasi admin dummy).
6. **Tutup shift**: ringkasan (penjualan per metode, kas seharusnya), input kas fisik, **selisih** ditampilkan, rekap yang dapat dicetak.

### B. Manajemen anggota (Admin)

1. **Dashboard**: kartu ringkasan (penjualan hari ini, jumlah anggota aktif, total saldo anggota, stok menipis), grafik penjualan 7/30 hari, transaksi terbaru, dan produk terlaris.
2. **Daftar anggota**: pencarian, filter status, paginasi, kolom (no. anggota, nama, unit kerja, status, saldo), tombol aksi.
3. **Detail anggota**: profil, kartu anggota (QR dummy), saldo, **mutasi saldo** (top-up gaji, pembelian, refund) dan riwayat belanja.
4. **Tambah/ubah anggota** (form dengan validasi) dan aktif/nonaktifkan.
5. **Top-up tunai** manual dari admin/kasir.
6. **Top-up potong gaji bulanan** (alur andalan, tampilkan dengan baik): pilih periode → unggah CSV contoh (tombol "Gunakan file contoh") → **pratinjau** dengan beberapa baris bermasalah (anggota tidak dikenal, jumlah tidak valid, baris ganda) → **rekonsiliasi** (jumlah baris dan total vs total diterima) → **Konfirmasi** → saldo anggota bertambah dan tercatat di mutasi. Satu periode hanya dapat dikonfirmasi sekali.
7. **Produk dan stok (versi ringan)**: daftar produk (barcode, harga, stok, stok minimum), indikator stok menipis, tambah/ubah produk. Cukup untuk mendukung realisme.
8. **Laporan penjualan** sederhana (per hari, per metode bayar, per kasir) dengan tombol ekspor (dummy yang menghasilkan CSV sungguhan dari data dummy).

### C. PWA Anggota (mobile-first)

1. **Login** (no. anggota + password dummy), lalu **Beranda**: sapaan, **kartu saldo**, **kartu anggota dengan QR/nomor** untuk dipindai kasir, pintasan (Belanja, Pesanan, Riwayat), dan informasi top-up gaji bulan berjalan.
2. **Katalog belanja**: kategori, pencarian, kartu produk (foto placeholder yang rapi, harga, label stok), detail produk.
3. **Keranjang dan checkout**: pembayaran dengan saldo (PIN), QRIS (simulasi), atau bayar di toko; ringkasan; pilihan **ambil di toko**.
4. **Pesanan**: daftar dan detail dengan status (Menunggu pembayaran → Dibayar → Disiapkan → Siap diambil → Selesai), kode ambil. Admin/kasir dapat mengubah status dari bagian A/B sehingga perubahan terlihat di sini.
5. **Saldo**: riwayat mutasi dengan keterangan jelas dan catatan bahwa saldo hanya untuk belanja (tidak dapat ditarik tunai).
6. **Profil**: data diri, ubah PIN, bantuan.
7. **Sifat PWA** (nyata, bukan sekadar tampilan): manifest, ikon, layar splash, dapat dipasang ("Tambahkan ke layar utama"), mode `standalone`, warna tema, dan banner "perlu koneksi internet" bila offline (service worker hanya menyimpan aset statis).

## 6. Yang disimulasikan (dan harus diberi label jujur di UI/README)

| Hal | Cara disimulasikan |
|---|---|
| Scan barcode | Tombol "Simulasi scan" + input keyboard |
| QRIS/payment gateway | QR dummy + tombol "Simulasikan pembayaran berhasil" |
| Login/otorisasi | Dummy, tanpa keamanan nyata |
| Data gaji | Berkas CSV contoh; sistem tidak mengakses data gaji |
| Printer struk | `window.print()` dengan CSS cetak |
| Backend/database | Data dummy di memori + `localStorage` |
| Pesanan online lintas perangkat | Hanya berjalan dalam satu peramban (bukan realtime lintas perangkat) |

Cantumkan di README bagian **"Yang nyata vs yang simulasi"** dan **"Yang akan dibangun pada versi sebenarnya"** agar client tidak salah mengira prototype sebagai produk final.

## 7. Data dummy (harus realistis dan konsisten)

- Nama koperasi sebagai variabel konfigurasi (tanyakan; default: "Koperasi Karya Sejahtera"). Logo dan warna utama juga variabel.
- **±40 anggota** dengan nama Indonesia yang wajar, nomor anggota berformat (mis. `KKS-0001`), unit kerja bervariasi, status campuran (beberapa nonaktif), saldo bervariasi (termasuk ada yang hampir nol).
- **±80 produk** khas toko koperasi (sembako, minuman, makanan ringan, alat tulis, kebersihan, kebutuhan harian) dengan barcode, satuan, harga dalam Rupiah yang masuk akal, stok bervariasi (beberapa menipis, satu-dua habis).
- Riwayat penjualan 30 hari terakhir yang menghasilkan grafik yang masuk akal (ada pola akhir pekan/awal bulan).
- Beberapa pesanan online di berbagai status. Satu berkas CSV contoh top-up gaji (±30 baris, 3-4 baris bermasalah).
- Format: Rupiah tanpa desimal (`Rp 12.500`), tanggal Indonesia, zona Asia/Jakarta. **Tidak ada** data pribadi asli dan tidak ada nama merek/logo pihak lain yang dipakai tanpa izin (gunakan placeholder produk generik).

## 8. Arah desain

- Tampilan **bersih, hangat, tepercaya**, cocok untuk koperasi, bukan tampilan "template dashboard generik". Tentukan satu arah visual yang jelas (palet 1 warna utama + netral + 1 aksen, satu keluarga tipografi, radius dan bayangan konsisten) dan terapkan lewat token desain di satu tempat.
- **POS**: tombol besar, kontras tinggi, informasi total selalu terlihat, tahap pembayaran terlihat jelas. **Admin**: tabel rapi, hierarki informasi jelas. **PWA**: terasa seperti aplikasi belanja modern (kartu, bottom navigation, ukuran sentuh ≥ 44 px).
- Setiap layar punya status **kosong, memuat, dan error** yang dirancang (gunakan *skeleton* singkat untuk kesan nyata).
- Transisi halus dan singkat; tidak ada animasi berlebihan. Pastikan terbaca baik di proyektor/layar presentasi.
- Bahasa antarmuka: **Indonesia**, nada ramah dan jelas. Aksesibilitas dasar: kontras cukup, label form, navigasi keyboard di POS.

## 9. Aturan kerja

1. **Jangan menulis kode sebelum rencana disetujui.** Ajukan maksimal 6 pertanyaan (nama koperasi, logo/warna, jumlah dan jenis barang yang mewakili, tujuan presentasi, jenis perangkat demo, dll.), lalu usulkan rencana untuk 3 tahap di bawah.
2. **Kerjakan per tahap**, tunjukkan hasil di akhir tiap tahap, dan tunggu umpan balik sebelum lanjut.
3. **Bertanya, jangan menebak**, bila ada hal yang belum jelas, tetapi jangan menghentikan pekerjaan untuk hal kecil; ambil asumsi yang wajar dan catat di `docs/ASUMSI.md`.
4. Jangan menambah fitur di luar daftar. Jangan membuat abstraksi atau infrastruktur yang tidak dibutuhkan prototype.
5. Setelah tiap tahap: jalankan `build`, pastikan tidak ada error di konsol, dan uji alur demo. Jangan mengklaim selesai bila belum dijalankan.
6. Jangan mengarang fitur atau menjanjikan kemampuan yang tidak ada di prototype. Semua yang disimulasikan harus diberi label.
7. Laporan akhir tiap tahap singkat: apa yang dibuat, cara menjalankannya, dan apa yang belum.

## 10. Tahap pengerjaan

| Tahap | Isi | Selesai bila |
|---|---|---|
| **1. Fondasi + data + desain** | Proyek, token desain, komponen dasar, data dummy dan store bersama, Demo Bar, kerangka tiga area, halaman login | Bisa berganti peran, data dummy tampil di daftar sederhana, desain konsisten |
| **2. Kasir + PWA anggota** | Seluruh alur A (termasuk split payment, struk, tutup shift) dan alur C (kartu, katalog, checkout, pesanan, saldo), PWA dapat dipasang | Skenario demo 1-3 (bagian 11) berjalan mulus |
| **3. Admin + polesan + serah terima** | Seluruh alur B (dashboard, anggota, top-up gaji, laporan), sinkronisasi antarbagian, status kosong/error, polesan visual, README, deploy | Seluruh skenario demo berjalan; build bersih; tautan publik siap |

## 11. Skenario demo untuk client (harus dapat dijalankan tanpa hambatan, 5-7 menit)

1. **Kasir menjual tunai**: buka shift → scan beberapa barang → bayar tunai → struk.
2. **Anggota belanja di kasir dengan saldo + tunai (split)**: pilih anggota → total melebihi saldo → bayar saldo (PIN) + sisa tunai → struk menampilkan sisa saldo.
3. **Anggota membuka PWA**: saldo sudah berkurang sesuai transaksi tadi → lihat riwayat → kartu anggota QR → pesan barang online (saldo) → status pesanan.
4. **Admin memproses pesanan** dan melihat dashboard: penjualan hari ini ikut bertambah.
5. **Admin mengimpor top-up potong gaji bulanan**: pratinjau dengan beberapa error → rekonsiliasi → konfirmasi → saldo anggota bertambah (terlihat di PWA).
6. **Kasir menutup shift**: ringkasan, selisih kas, rekap.

## 12. Kriteria selesai

- Seluruh skenario demo (bagian 11) berjalan dari awal sampai akhir tanpa error di konsol, setelah **Reset data demo**.
- Tampil baik di tiga ukuran: HP (≤ 400 px), tablet landscape (POS), dan desktop 1366-1920 px.
- PWA dapat dipasang dan dibuka dalam mode standalone; banner offline muncul bila koneksi hilang.
- Seluruh yang disimulasikan diberi label; README memuat "yang nyata vs simulasi".
- Tautan publik (deploy statis) dan panduan singkat menjalankan lokal.
- Tidak ada teks "lorem ipsum", gambar rusak, tombol mati, atau layar kosong tanpa penjelasan.

## 13. Larangan

- Jangan membuat backend, database, atau integrasi pihak ketiga.
- Jangan memakai data pribadi asli, logo/merek pihak lain, atau menampilkan klaim keamanan/legal yang tidak dibuktikan.
- Jangan menambah fitur di luar daftar atau menambah dependensi tanpa bertanya.
- Jangan mengubah data dummy secara acak antar muat ulang (demo harus dapat diulang dan konsisten).
