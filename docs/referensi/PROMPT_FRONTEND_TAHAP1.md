# PROMPT FRONTEND — Aplikasi Koperasi Soepraoen, Tahap 1 (Kasir, Admin, dan Belanja Anggota)

> **Cara pakai:** repo frontend adalah repo prototype yang sudah ada (`koperasi-soepraoen`). Pindahkan spesifikasi prototype lama ke `docs/arsip/spec-prototype.md`, simpan file ini sebagai `docs/spec.md`, dan taruh `openapi.json` dari backend di `docs/openapi.json`. `CLAUDE.md` tetap merujuk ke `docs/spec.md`. Mulai sesi dengan: *"Baca docs/spec.md, docs/ASUMSI.md, dan docs/openapi.json. Jangan menulis kode dulu. Kritik spesifikasi, daftar pertanyaan yang ambigu, lalu usulkan rencana Milestone F0."*

---

## 1. Peran dan konteks

Kamu adalah senior frontend engineer yang mengubah **prototype yang sudah disetujui** menjadi frontend produksi aplikasi **Koperasi Soepraoen**. Tahap 1 mencakup **kasir (POS)**, **panel admin toko**, dan **aplikasi anggota** (belanja online, pesanan, saldo, bayar di kasir dengan kode QR).

Backend (Laravel REST API) dikembangkan **terpisah**; kontraknya adalah `docs/openapi.json`. **Semua logika bisnis (harga, total, stok, saldo, otorisasi) ada di backend.** Frontend menampilkan, mengumpulkan input, dan memberi umpan balik yang jelas, serta tidak menjadi sumber kebenaran untuk uang. Frontend dan API berjalan di **domain yang sama** (Nginx menyajikan berkas statis dan meneruskan `/api`).

Skala: 1–2 kasir, 1.000+ anggota. Kasir memakai komputer/tablet dengan scanner barcode (keyboard-wedge) dan printer struk thermal; anggota memakai HP (PWA).

## 2. Titik awal: prototype (wajib dibaca)

Repo ini sudah berisi prototype yang berjalan dan disetujui pengurus. **Jangan memulai dari nol dan jangan merancang ulang tampilan.**

### Dipakai ulang apa adanya
- **Stack**: Vue 3 + TypeScript + Vite, Vue Router (hash history, tiga area `/pos`, `/admin`, `/app`), Pinia, Tailwind CSS v4 (`@tailwindcss/vite`), `vite-plugin-pwa`.
- **Identitas visual & token desain** di `src/styles/main.css` (`@theme`): hijau tua `#16463A` (warna utama), emas `#B08D4C` (aksen tipis), latar `#F4F4EE`; huruf **Fraunces** (judul & angka besar) dan **Plus Jakarta Sans** (teks), di-host sendiri di `public/fonts`. Logo sementara `BrandLogo`, motif `RoofMotif`.
- **Komponen UI** di `src/components/ui/` (`UiButton`, `UiInput`, `UiCard`, `UiBadge`, `UiDialog`, `UiState`, `UiSkeleton`, `UiAvatar`, `UiIcon`, `UiSegmented`) dan komponen bersama (`PinPad`, `MoneyInput`, `StatCard`, `ProductThumb`, `Pagination`, `AppToaster`).
- **Layout dan layar**: `layouts/AdminLayout.vue`, `layouts/MemberLayout.vue`, `views/pos/*`, `views/admin/*`, `views/app/*`, dan dialog kasir di `components/pos/*`. Alur dan teks antarmukanya adalah acuan perilaku.
- **Util**: `lib/format.ts` (Rupiah, tanggal Indonesia, WIB), `lib/time.ts`, `lib/pwa.ts`, `lib/toast.ts`, `lib/payroll.ts` (hanya label/alasan baris bermasalah; validasinya pindah ke backend), `lib/reports.ts` (hanya bila masih diperlukan untuk penyajian).
- Ikon PWA, manifest (warna tema `#16463A`), dan konfigurasi service worker (aset statis saja).

### Diganti
- `src/stores/data.ts` (data demo + `localStorage`) → **klien API + TanStack Query**. Aksi seperti `checkout`, `placeOrder`, `confirmPayroll` menjadi pemanggilan endpoint; nama dan bentuk pemanggilan di komponen sebisa mungkin dipertahankan agar perubahan di layar minimal.
- `src/types.ts` → tipe hasil generate dari OpenAPI (`src/api/`). Tipe buatan tangan dihapus.
- `src/stores/session.ts` → sesi berbasis autentikasi backend (Sanctum SPA, cookie).
- Semua label **"Simulasi ..."** diganti perilaku nyata: scan barcode lewat scanner, QRIS lewat gateway (status pending → paid), kode bayar dan QR tagihan dari backend.

### Dihapus
- `src/mock/` (data dummy), `components/DemoBar.vue`, `DemoHint`, tombol "Reset data demo", penanda "PROTOTYPE", bingkai HP (`PhoneShell`) untuk tampilan desktop, `HomeView` sebagai pemilih peran demo (diganti halaman masuk/pengalihan sesuai peran).
- **Top-up tunai** (`components/admin/TopupCashDialog.vue` dan tombolnya di detail anggota): keputusan final, saldo tidak dapat ditambah tunai.
- Kode yang hanya ada untuk demo (`useFakeLoading`, data per hari yang deterministik, sinkron antar-tab lewat event `storage`).

### Struktur proyek
Pertahankan struktur prototype (`views/`, `components/`, `layouts/`, `lib/`, `stores/`) dan **tambahkan**:
```
src/
  api/      # klien dari OpenAPI, tipe hasil generate (jangan diedit manual)
  queries/  # composable TanStack Query per domain (produk, pesanan, saldo, ...)
  mocks/    # MSW handlers dari openapi.json
  i18n/     # teks antarmuka (dipindah bertahap dari template)
```
Jangan memindahkan seluruh kode ke struktur `features/` sekaligus; usulkan bila memang perlu, dengan alasan.

## 3. Ruang lingkup

### Termasuk tahap 1
- Login (kasir, admin, anggota) dan navigasi berbasis peran
- **POS**: buka/tutup shift, transaksi, pembayaran tunai/QRIS/saldo (campuran), **pembayaran saldo dengan kode QR** (scan kode anggota atau tampilkan QR tagihan), struk, void/retur, tahan keranjang, proses pesanan online "bayar di toko"
- **Admin**: dashboard, produk, kategori, satuan, barcode, impor produk, stok, opname, pembelian, supplier, anggota, saldo anggota (riwayat, penyesuaian), **top-up potong gaji bulanan**, impor saldo awal, pesanan online, laporan, audit log
- **Anggota**: katalog, pencarian, detail produk, keranjang, checkout, pesanan & kode ambil, saldo dan riwayatnya, **menu Bayar** (tunjukkan kode / scan QR kasir), ubah PIN, profil
- PWA (dapat dipasang)

### Di luar tahap 1
Simpan pinjam, pengantaran, voucher/promo, push notification, **mode offline kasir**, aplikasi mobile native, **top-up tunai**, **top-up online**, **penarikan saldo**.

## 4. Stack tambahan (usulan; kritik bila ada yang lebih baik)

Di atas stack prototype (bagian 2):
- **TanStack Query (vue-query)** untuk data server
- Tipe API dari OpenAPI (`openapi-typescript`) + klien tipis (`openapi-fetch` atau `fetch`). **Dilarang menulis tipe respons API secara manual.**
- Validasi form: Zod atau Valibot (pilih satu)
- Test: **Vitest** + Vue Test Utils, **Playwright** (alur kritis), **MSW** untuk mock API
- ESLint + Prettier

> Bila kamu menilai pilihan lain lebih cocok, jelaskan alasannya dalam rencana; **jangan beralih tanpa persetujuan.**

## 5. Aturan kerja (wajib)

1. **Jangan menulis kode sebelum rencana disetujui.** Untuk setiap milestone: usulkan rencana (rute, komponen, state, test), tunggu persetujuan, baru implementasi.
2. **Satu milestone/fitur per sesi.** Jangan mengerjakan yang belum diminta.
3. **Bertanya, jangan menebak,** bila perilaku UI atau aturan bisnis ambigu. Bila prototype dan spesifikasi ini berbeda, spesifikasi ini yang berlaku; catat perbedaannya di `docs/ASUMSI.md`.
4. Ikuti struktur, komponen, dan pola yang sudah ada di prototype. **Jangan menambah dependensi** di luar bagian 4 tanpa bertanya.
5. Bila backend belum siap, pakai **MSW yang dibuat dari `openapi.json`**, dan tandai jelas bagian yang masih memakai mock. Bila kontrak API terasa kurang atau salah, **catat di `docs/API-REQUESTS.md`** (endpoint, alasan, usulan); jangan menyiasatinya diam-diam di frontend.
6. Setelah selesai, laporkan: file yang diubah, keputusan, hal yang belum selesai, cara menjalankan test. Jangan mengklaim selesai bila lint, type-check, build, dan test belum dijalankan.
7. Jangan mengarang endpoint atau field. Semuanya harus ada di `openapi.json`.
8. Kode seperlunya: tanpa komentar yang mengulang kode, tanpa kode mati, tanpa komponen "generik" yang belum dipakai dua kali.

## 6. Aturan teknis

### Uang dan data
- **Backend menghitung total.** Frontend boleh menampilkan *perkiraan* total keranjang, tetapi nilai final di konfirmasi dan struk **berasal dari respons API**. Nilai uang berupa integer rupiah; **tidak ada float** di sisi klien.
- Jangan menyimpan data sensitif di `localStorage`. Pengecualian: draf keranjang anggota (produk dan qty, tanpa harga final) dan preferensi UI (mis. ukuran kertas struk).
- Autentikasi: **Sanctum SPA (cookie HttpOnly + CSRF)**; tidak ada token di storage. Tangani `401` dengan logout bersih ke halaman masuk area tersebut dan `403` dengan pesan/halaman yang jelas.
- Tangani `Idempotency-Key`: satu kunci per **niat pembayaran** (bukan per klik), dipakai ulang saat percobaan ulang. Nonaktifkan tombol bayar selama permintaan berjalan.
- Tampilkan pesan berdasarkan `code` dari error API, dengan teks bahasa Indonesia yang jelas dan tindakan lanjutan. Minimal: `STOCK_INSUFFICIENT`, `WALLET_INSUFFICIENT`, `WALLET_EMPTY`, `PIN_INVALID`, `PIN_LOCKED`, `SHIFT_NOT_OPEN`, `PAY_CODE_INVALID`, `PAY_CODE_EXPIRED`, `PAY_CODE_USED`, `PAY_CODE_NOT_OWNER`, `POS_BILL_EXPIRED`, `POS_BILL_CLOSED`, `MEMBER_INACTIVE`, `PERIOD_ALREADY_CONFIRMED`, `RECONCILIATION_MISMATCH`, `SUPERVISOR_AUTH_FAILED`. Gunakan teks yang sudah ada di prototype bila ada (mis. "Kode sudah kedaluwarsa. Minta anggota membuat kode baru.").
- **Pembaruan status** (kode bayar dipindai/lunas, QR tagihan dibayar, QRIS lunas): polling endpoint status sesuai kontrak (mis. tiap 2 detik), berhenti saat status akhir, saat layar ditutup, atau saat kedaluwarsa.

### UI/UX umum
- Bahasa antarmuka: **Indonesia**, nada ramah dan jelas (ikuti teks prototype). Teks dipindahkan bertahap ke `src/i18n/`.
- Setiap layar punya status **loading (skeleton), kosong, dan error** yang dirancang; pola `UiState` dan `UiSkeleton` dari prototype.
- Aksesibilitas: label form, fokus terlihat, kontras ≥ WCAG AA (pasangan warna prototype sudah dicek; emas tidak dipakai untuk teks kecil di atas putih), navigasi keyboard di POS, target sentuh ≥ 44 px.
- Responsif: `/app` mobile-first; `/pos` untuk layar 10–15" landscape; `/admin` desktop, tetap usable di tablet.

## 7. Layar dan perilaku

Bagian bertanda **(ada di prototype)** dipertahankan tampilan dan alurnya, hanya disambungkan ke API. Bagian bertanda **(baru)** dirancang mengikuti gaya prototype.

### 7.1 Umum
- Halaman masuk per area (ada di prototype): `/pos/login`, `/admin/login`, `/app/login`; tampilan dua kolom (`AuthSplit`) untuk kasir & admin, layar penuh untuk anggota. Setelah masuk, pengguna diarahkan sesuai peran; pengguna yang membuka area di luar perannya mendapat 403 yang jelas.
- Ubah password, indikator koneksi (banner offline, ada di prototype), halaman 403/404 (baru).

### 7.2 POS (kasir) — prioritas tertinggi, cepat dan minim klik (ada di prototype)
- **Buka shift**: input kas awal (`OpenShift`). Tanpa shift terbuka, layar transaksi terkunci dengan penjelasan.
- **Layar transaksi** (`PosHome`, satu layar penuh):
  - Kolom scan/cari **selalu terfokus**. Scanner mengetik barcode + Enter → cari barcode → tambah item (item sama → qty bertambah). Barcode tak ditemukan → sorotan visual dan pesan jelas, kolom dikosongkan agar scan berikutnya terbaca.
  - Pencarian nama/SKU dengan debounce; grid produk cepat dengan tab kategori dan "Favorit".
  - Keranjang: ubah qty, hapus item, diskon (sesuai batas API; di atas batas minta otorisasi admin).
  - **Tidak ada tombol "Pilih anggota".** Panel keranjang menampilkan petunjuk: "Bayar pakai saldo anggota? Saat bayar, scan kode dari menu Bayar di aplikasi anggota." Untuk pesanan online "bayar di toko", panel menampilkan anggota pemesan.
  - **Tahan/lanjutkan** transaksi (beberapa keranjang tertahan).
  - **Pesanan online**: daftar pesanan (siap disiapkan, siap diambil, bayar di toko); muat pesanan "bayar di toko" ke kasir (item terkunci); serah terima pesanan dengan mencocokkan **kode ambil** (di prototype cukup tombol "Serahkan ke anggota"; kini wajib memasukkan kode).
  - Pintasan keyboard: F2 cari, F4 bayar, F8 tahan, F9 tidak dipakai (dulu simulasi scan), Esc tutup dialog; daftar pintasan (`?`).
- **Dialog pembayaran** (`PaymentDialog`), urutan langkah "Metode → Detail → Lunas", sisa tagihan selalu terlihat:
  - **Tunai**: input uang diterima, tombol pecahan cepat ("Uang pas" dan pembulatan), kembalian.
  - **QRIS**: QR dari gateway, status `pending → paid` (polling), opsi batal.
  - **Saldo anggota** dengan dua cara:
    - *Scan kode anggota* (default): kolom kode terfokus (scanner/ketik 12 digit + Enter) → API tebus kode → tampil nama & nomor anggota serta nominal saldo yang dipakai → bila lunas langsung selesai; bila saldo kurang, otomatis pindah ke tab Tunai untuk sisa tagihan. Pesan error per `code`. **Kasir tidak memasukkan PIN.**
    - *Tampilkan QR tagihan*: buat tagihan lewat API → tampilkan QR + nominal + "Menunggu anggota membayar dari aplikasi…" → polling status → setelah anggota mengonfirmasi, pembayaran saldo masuk otomatis (lalu selesai atau lanjut tunai/QRIS untuk sisa).
    - Menutup dialog sebelum lunas membatalkan kode/tagihan lewat API.
  - Maksimal satu pembayaran saldo per transaksi.
- **Setelah bayar**: dialog "Transaksi berhasil", **struk** (7.6), tombol "Transaksi baru" (fokus kembali ke kolom scan).
- **Riwayat transaksi hari ini**: cetak ulang struk, **void/retur** dengan alasan dan otorisasi admin (input kredensial/PIN admin sesuai API).
- **Tutup shift** (`PosCloseShift`): ringkasan per metode (tunai, QRIS, saldo), kas seharusnya, input kas fisik, selisih, konfirmasi, cetak rekap.

### 7.3 Admin
Ada di prototype (sambungkan ke API):
- **Dashboard**: kartu ringkasan (penjualan hari ini, anggota aktif, total saldo beredar, stok menipis), grafik penjualan 7/30 hari (`SalesChart`, SVG buatan sendiri), transaksi terbaru, produk terlaris, pesanan yang perlu disiapkan.
- **Anggota**: daftar (cari, filter status, paginasi), tambah/ubah dengan validasi, aktif/nonaktifkan, detail anggota (profil, saldo, mutasi saldo, riwayat belanja). **Hapus tombol top-up tunai** dan kartu QR anggota (tidak dipakai lagi). Tambahkan **reset PIN** dan **penyesuaian saldo** (baru, lihat bawah).
- **Top-up potong gaji bulanan** (`AdminPayroll`): pilih periode → unggah CSV (`periode, no_anggota, nama, unit_kerja, nominal_potong`) → **pratinjau dengan baris bermasalah** (nomor tidak dikenal, nominal tidak valid, baris ganda, anggota nonaktif, periode berbeda) + unduh baris bermasalah → **rekonsiliasi** (jumlah baris, total kredit, total bermasalah, dana diterima, checklist pemeriksaan) → **konfirmasi** → hasil. Periode yang sudah dikonfirmasi terkunci. Tombol "Gunakan file contoh" dihapus (atau diganti tautan unduh templat CSV kosong). Tambahkan **riwayat batch** per periode (baru).
- **Pesanan online**: tab per status, ubah status (siapkan → siap diambil → selesai dengan kode ambil), batalkan dengan alasan.
- **Produk & stok**: daftar (cari, filter, paginasi), indikator stok menipis, tambah/ubah (`ProductFormDialog`; tambah barcode ganda, foto, status aktif, "tampil online", favorit kasir).
- **Laporan**: rentang (hari ini, 7 hari, 30 hari, bulan ini, kustom), per hari, per metode bayar, per kasir (kanal online terpisah), produk terlaris; ekspor CSV/Excel.

Baru (rancang mengikuti gaya admin prototype):
- **Kategori dan satuan**.
- **Impor produk** (Excel/CSV): unggah → pratinjau dengan error per baris → konfirmasi.
- **Stok**: stok saat ini, kartu stok per produk, **opname** (input hitungan fisik, tampilkan selisih sebelum konfirmasi), penyesuaian dengan alasan.
- **Supplier dan pembelian** (barang masuk).
- **Penyesuaian saldo anggota**: nominal (+/−), alasan wajib, konfirmasi; tercatat di mutasi dan audit log. Ini satu-satunya cara admin mengubah saldo di luar potong gaji dan saldo awal.
- **Impor saldo awal** (sekali saat migrasi): unggah CSV → pratinjau → rekonsiliasi (total file vs total) → konfirmasi → hasil; peringatan bahwa batch hanya dapat dijalankan sekali.
- **Laporan tambahan**: laba kotor, stok, rekap shift, saldo anggota & rekonsiliasi.
- **Audit log** (lihat saja, filter).

### 7.4 Anggota (mobile-first, ada di prototype)
- **Navigasi bawah**: Beranda, Belanja, **Bayar** (tombol tengah menonjol), Pesanan, Profil. Riwayat saldo dibuka dari beranda.
- **Beranda**: sapaan, **kartu saldo** (hijau tua berbingkai emas; sembunyikan/tampilkan saldo; tombol "Bayar di kasir"), pintasan (Belanja, Pesanan, Riwayat), pesanan aktif dengan kode ambil, info top-up potong gaji bulan berjalan (nominal + "sudah masuk" / "menunggu diproses pengurus"), aktivitas saldo terakhir, ajakan pasang aplikasi.
- **Belanja**: kategori, pencarian, kartu produk (foto atau placeholder inisial, harga, label stok/habis), detail produk, paginasi atau infinite scroll.
- **Keranjang & checkout**: ubah qty (validasi stok dari API), pengambilan di toko (jam toko), pembayaran **saldo (PIN)**, **QRIS** (status pending → paid), atau **bayar di toko**; bila saldo tidak cukup, pilihan saldo dinonaktifkan dan diarahkan ke metode lain.
- **Pesanan**: tab Aktif/Riwayat; detail dengan tahapan status beserta waktu, **kode ambil** besar, batas waktu pembayaran (hitung mundur dari data server), batalkan bila diizinkan.
- **Bayar (di kasir)** (`AppPay`):
  - *Tunjukkan kode*: masukkan PIN → kode bayar (QR + 12 digit berkelompok) dengan hitung mundur masa berlaku dan label "sekali pakai" → polling status: "Kasir sedang memproses" → **"Pembayaran berhasil"** (nominal saldo terpakai, nomor struk, total belanja & sisa dibayar di kasir bila split, sisa saldo) / "Kode sudah kedaluwarsa" / "Pembayaran dibatalkan kasir" (+ "Buat kode baru"). Saldo kosong → keadaan kosong dengan penjelasan, tanpa meminta PIN.
  - *Scan QR kasir*: buka kamera untuk memindai QR tagihan → detail tagihan (toko, kasir, nominal, dibayar dari saldo, sisa di kasir bila saldo kurang) → PIN → "Pembayaran berhasil". Tagihan tidak berlaku → pesan + "Scan ulang".
  - Kode QR ditampilkan sebagai **QR sungguhan** (ganti `DummyQr`); pemindaian kamera memakai API browser (`BarcodeDetector` bila tersedia) atau library ringan **setelah disetujui** (lihat keputusan terbuka).
- **Saldo**: saldo saat ini dan riwayat mutasi (top-up potong gaji per periode, saldo awal, pembelian, refund, penyesuaian dengan alasan), keterangan bahwa saldo bertambah dari potong gaji bulanan dan **hanya untuk belanja** (tidak ada tombol tarik/top-up).
- **Profil**: data diri (unit kerja, HP, anggota sejak, status), **buat/ubah PIN** (PIN lama → PIN baru → ulangi), ubah password, pasang di layar utama, bantuan/FAQ, keluar.

### 7.5 PWA
- Manifest, ikon, splash; dapat dipasang. Service worker hanya meng-cache **aset statis**. **Jangan meng-cache respons API** yang berkaitan dengan uang, stok, saldo, kode bayar, atau pesanan. Pesan "perlu koneksi internet" bila offline; pembayaran, kode bayar, dan checkout **tidak boleh** dilakukan saat offline.
- Mekanisme pembaruan versi yang jelas ("Ada pembaruan, muat ulang").

### 7.6 Struk (ada di prototype: `ReceiptDialog`, `ReceiptPaper`)
- Dicetak lewat `window.print()` dengan CSS cetak (hanya `.print-area`) untuk kertas **58 mm dan 80 mm** (pilihan disimpan sebagai preferensi). Isi dari API: nama koperasi & toko, alamat, nomor struk, waktu, kasir, item, subtotal, diskon, total, metode bayar, uang diterima, kembalian, anggota, **sisa saldo** (bila bayar dengan saldo).
- Cetak langsung ESC/POS **bukan** bagian awal; usulkan opsi dan risikonya bila dibutuhkan.

## 8. Test (wajib)

- **Unit/komponen (Vitest)**: format Rupiah, perhitungan sisa tagihan pembayaran campuran, parsing input scanner, pemetaan `code` error → pesan, validasi form, hitung mundur kode bayar.
- **E2E (Playwright, dengan MSW atau backend uji)**:
  1. Kasir: buka shift → scan barang → bayar tunai → struk → tutup shift
  2. Kasir + anggota: anggota menampilkan kode bayar (PIN salah lalu benar) → kasir scan kode → lunas; layar anggota berubah menjadi "Pembayaran berhasil"
  3. Kasir + anggota: QR tagihan → anggota scan + PIN → saldo kurang → sisa dibayar tunai → struk menampilkan sisa saldo
  4. Kode bayar kedaluwarsa / dipakai ulang → pesan yang benar di kasir
  5. Kasir: klik bayar dua kali tidak menggandakan transaksi
  6. Anggota: cari produk → keranjang → checkout saldo → lihat pesanan & kode ambil
  7. Admin: top-up potong gaji dengan baris bermasalah → rekonsiliasi → konfirmasi → periode terkunci
  8. Admin: impor produk dengan baris error → perbaiki → konfirmasi
  9. Guard peran: anggota tidak bisa membuka `/admin` atau `/pos`
- Pemeriksaan: `vue-tsc --noEmit`, ESLint, build, dan test harus hijau sebelum menyatakan milestone selesai.

## 9. Milestone

| # | Milestone | Selesai bila |
|---|---|---|
| F0 | Fondasi di atas prototype: hapus perangkat demo (bagian 2), lint/test, klien OpenAPI, MSW dari OpenAPI, TanStack Query, sesi Sanctum, guard peran, login ketiga area | Login semua peran dengan mock, test hijau, README diperbarui |
| F1 | Admin: produk, kategori, satuan, barcode, impor produk | CRUD + impor dengan pratinjau error |
| F2 | Admin: stok, kartu stok, supplier, pembelian, opname | Kartu stok dan opname berfungsi |
| F3 | POS inti: shift, scan, keranjang, diskon, tahan, bayar tunai, struk 58/80 mm, riwayat, void/retur, tutup shift | E2E kasir tunai lolos |
| F4 | Saldo di POS & aplikasi: **kode bayar**, **QR tagihan**, pembayaran campuran, QRIS (pending/paid), menu Bayar anggota, PIN | E2E 2–5 lolos |
| F5 | Admin: anggota, saldo & mutasi, penyesuaian saldo, reset PIN, top-up potong gaji + riwayat batch, impor saldo awal | Kedua impor dengan pratinjau, rekonsiliasi, dan konfirmasi berfungsi |
| F6 | Anggota: beranda, katalog, keranjang, checkout, pesanan & kode ambil, saldo, profil | E2E belanja anggota lolos |
| F7 | Pesanan online (admin & kasir), dashboard, laporan + ekspor, audit log | Semua laporan sesuai kontrak API |
| F8 | PWA, polesan UX, aksesibilitas, performa, panduan deployment (satu domain dengan API) | Audit Lighthouse (PWA, a11y) memenuhi target yang disepakati |

## 10. Keputusan terbuka (jawab sebelum milestone terkait)

1. ~~Vue atau React~~ **Diputuskan: Vue 3 (lanjutan prototype)**
2. ~~Penyimpanan token~~ **Diputuskan: Sanctum SPA dengan cookie HttpOnly (satu domain)**
3. Perangkat kasir: komputer atau tablet? Printer apa (58/80 mm, USB/Bluetooth)? Scanner berjenis keyboard-wedge?
4. Pemindaian QR di aplikasi anggota: `BarcodeDetector` bawaan browser (tidak tersedia di semua browser, terutama iOS Safari) atau library ringan (perlu dependensi baru)? Pembuatan QR: library ringan (perlu persetujuan)
5. Login kasir: pilih nama + PIN di perangkat POS (seperti prototype) atau username + password (ikuti keputusan backend)
6. ~~Identitas visual~~ **Diputuskan: mengikuti prototype (hijau tua + emas, Fraunces + Plus Jakarta Sans); logo resmi menyusul**
7. ~~Kartu anggota ber-QR~~ **Diganti menu Bayar (kode bayar sekali pakai)**

## 11. Larangan

- Jangan merancang ulang tampilan yang sudah ada di prototype; perubahan visual harus diusulkan dulu.
- Jangan menghitung nilai uang final di klien atau mempercayai nilai di klien untuk transaksi.
- Jangan meminta PIN anggota di layar kasir; PIN hanya dimasukkan anggota di aplikasinya.
- Jangan meng-cache respons API sensitif; jangan menyimpan PIN/password/token di tempat yang tidak disepakati.
- Jangan menulis tipe API manual; jangan memakai endpoint/field di luar `openapi.json`.
- Jangan membuat UI top-up tunai, top-up online, atau penarikan saldo.
- Jangan membuat fitur di luar tahap 1, mode offline kasir, atau aplikasi native.
- Jangan menambah dependensi tanpa persetujuan.
