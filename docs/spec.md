# PROMPT BACKEND — Aplikasi Koperasi Soepraoen, Tahap 1 (Kasir, Stok, Saldo Anggota, Belanja Online)

> **Cara pakai:** buat repo backend baru (mis. `koperasi-soepraoen-api`), simpan file ini sebagai `docs/spec.md`, lalu buat `CLAUDE.md` singkat yang merujuk ke sini (bagian "Aturan kerja" dan "Aturan teknis" boleh disalin ke `CLAUDE.md`). Mulai sesi dengan: *"Baca docs/spec.md. Jangan menulis kode dulu. Kritik spesifikasi ini, daftar pertanyaan yang ambigu, lalu usulkan rencana Milestone 0."*
>
> **Rujukan perilaku:** prototype frontend yang sudah disetujui pengurus ada di repo `koperasi-soepraoen` (Vue). Alur, istilah, dan aturan bisnis di prototype adalah acuan; bila spesifikasi ini dan prototype berbeda, **spesifikasi ini yang berlaku** dan perbedaannya dicatat.

---

## 1. Peran dan konteks

Kamu adalah senior backend engineer (Laravel) yang membangun **REST API** untuk aplikasi **Koperasi Soepraoen**. Koperasi memiliki dua unit usaha (toko dan simpan pinjam). **Tahap 1**: unit toko — kasir (POS), stok, saldo anggota (dompet belanja), dan belanja online anggota — serta **simpan pinjam** (ditarik ke tahap 1 atas permintaan klien, 2026-12-12; lihat bagian 12 dan `docs/SIMPAN-PINJAM.md`). SHU dan pembukuan lengkap **bukan** bagian tahap 1.

Skala: 1–2 kasir aktif, 1.000+ anggota, satu toko. Satu VPS sudah cukup. **Jangan merancang microservice, event sourcing, atau infrastruktur berlebihan.**

Backend dikembangkan **terpisah** dari frontend. Kontrak antar keduanya adalah dokumen **OpenAPI** yang dihasilkan dari kode backend. Frontend hanya menjadi tampilan; **semua logika bisnis ada di backend.** Frontend dan API akan berjalan di **server dan domain yang sama** (Nginx menyajikan frontend statis dan meneruskan `/api` ke Laravel).

### Ringkasan alur bisnis (sesuai prototype)
- **Saldo anggota** hanya bertambah dari **top-up potong gaji bulanan** yang diproses admin (impor berkas dari bagian keuangan → pratinjau → rekonsiliasi → konfirmasi), ditambah **saldo awal** saat migrasi dan **penyesuaian** oleh admin untuk koreksi. **Tidak ada top-up tunai** dan tidak ada penarikan tunai.
- **Saldo dipakai** untuk belanja di kasir dan pesanan online.
- **Bayar saldo di kasir memakai kode QR dari aplikasi anggota** (mirip QRIS). Kasir **tidak memilih anggota dan tidak memasukkan PIN**:
  - *Tunjukkan kode*: anggota memasukkan PIN di aplikasinya → backend menerbitkan **kode bayar** (12 digit, juga isi QR) yang berlaku singkat dan sekali pakai → kasir memindai/mengetik kode itu.
  - *Scan QR kasir*: kasir membuat **QR tagihan** → anggota memindainya di aplikasi, melihat nominal, lalu mengonfirmasi dengan PIN.
  - Bila saldo kurang dari tagihan, saldo dipakai seluruhnya dan sisanya dibayar tunai/QRIS (pembayaran campuran).

## 2. Ruang lingkup

### Termasuk tahap 1
- Autentikasi, peran, dan hak akses (admin, kasir, anggota)
- Data anggota (nomor anggota `SPR-0001`, nama, unit kerja, HP, status, nominal potong gaji bulanan yang disepakati)
- Master produk, kategori, satuan, barcode, harga, foto, tampil online
- Stok berbasis buku mutasi (barang masuk, opname, penyesuaian) dan reservasi pesanan online
- Supplier dan pembelian sederhana
- Kasir/POS: shift, penjualan, tahan transaksi, diskon, pembayaran tunai/QRIS/saldo (termasuk campuran), struk, void/retur, tutup kasir, memproses pesanan online "bayar di toko"
- Saldo anggota: buku transaksi saldo, PIN, **kode bayar** dan **QR tagihan kasir**, top-up potong gaji bulanan (impor batch), migrasi saldo awal, penyesuaian admin, rekonsiliasi
- Pesanan online anggota (ambil di toko, kode ambil), reservasi stok, pembayaran saldo/QRIS/bayar di toko
- Laporan, audit log, backup
- Simpan pinjam: simpanan, pinjaman, potong gaji simpan pinjam, migrasi dari sistem lama (bagian 12)

### Di luar tahap 1 (jangan dibuat, jangan disiapkan secara berlebihan)
> Simpan pinjam sempat dipindahkan ke tahap 2 (2026-12-11), lalu **ditarik kembali ke tahap 1** atas permintaan klien (2026-12-12); lihat bagian 12.

SHU, jurnal/buku besar, pengantaran, voucher/promo kompleks, push notification, mode offline kasir, multi-cabang, **top-up tunai**, **top-up online via gateway**, **penarikan/pencairan saldo**.

## 3. Stack dan keputusan teknis

- PHP 8.3+, **Laravel versi stabil terbaru**, MySQL 8 (atau PostgreSQL bila lebih cocok; tanyakan sebelum memutuskan)
- Autentikasi: **Laravel Sanctum**. Untuk frontend web di domain yang sama: **mode SPA (cookie sesi HttpOnly + CSRF)**. Token API disiapkan nanti bila ada aplikasi mobile.
- Hak akses: `spatie/laravel-permission` (peran: `admin`, `kasir`, `anggota`)
- Dokumentasi API otomatis: **Scramble** atau Scribe, menghasilkan `openapi.json` yang di-commit setiap perubahan kontrak
- Test: **Pest** (atau PHPUnit). Static analysis: Larastan level 6+. Format: Laravel Pint
- Queue: database driver dulu (Redis opsional nanti). **Scheduler** untuk: melepas reservasi stok yang kedaluwarsa, menandai kode bayar dan QR tagihan yang kedaluwarsa, dan backup harian
- Pembaruan status ke layar (kode bayar dipindai, tagihan dibayar, pembayaran QRIS lunas): **polling** endpoint status (mis. tiap 2 detik). WebSocket (mis. Laravel Reverb) hanya bila disetujui
- Payment gateway: **Midtrans atau Xendit** di balik interface (`PaymentGateway`), implementasi pertama boleh *sandbox* saja. Tanyakan pilihan sebelum mengimplementasi

> Bila ada keputusan stack yang kamu anggap lebih baik, **sampaikan sebagai usulan beserta alasan, jangan langsung mengubah.**

## 4. Aturan kerja (wajib)

1. **Jangan menulis kode sebelum rencana disetujui.** Untuk setiap milestone: usulkan rencana (file yang akan dibuat/diubah, skema, endpoint, test), tunggu persetujuan, baru kerjakan.
2. **Satu milestone atau satu fitur per sesi/tugas.** Jangan mengerjakan fitur yang belum diminta.
3. **Bertanya, jangan menebak,** bila aturan bisnis ambigu. Kumpulkan pertanyaan dalam satu daftar singkat.
4. Ikuti struktur dan pola yang sudah ada. **Jangan membuat abstraksi baru** (repository pattern, DDD penuh, dsb.) tanpa diminta. Action/Service class sederhana boleh.
5. **Jangan menambah dependensi** tanpa bertanya, dengan menyebutkan alasan dan alternatifnya.
6. Setelah selesai, laporkan: file yang diubah, keputusan yang diambil, hal yang belum selesai, dan cara menjalankan test. Jangan mengklaim "selesai" bila test belum dijalankan.
7. **Jangan mengarang** nama paket, fungsi, atau opsi konfigurasi; verifikasi di dokumentasi/kode yang ada.
8. Tulis kode seperlunya. Tidak ada komentar yang hanya mengulang kode, tidak ada kode mati, tidak ada "TODO" tanpa nomor isu.
9. Catat asumsi dan keputusan di `docs/ASUMSI.md`; catat perubahan kontrak API di `docs/CHANGELOG-API.md`.

## 5. Aturan teknis

### Uang dan angka
- Semua nilai uang disimpan sebagai **integer rupiah** (`bigint`), **tidak pernah float/double**. Tidak ada desimal sen.
- Kuantitas stok: integer untuk pcs; `decimal(12,3)` hanya bila ada barang curah. Tanyakan dulu apakah ada barang curah.
- Zona waktu: simpan UTC, tampilkan Asia/Jakarta. Format API: ISO 8601.

### Buku transaksi (ledger), bukan kolom saldo
- **Stok** = jumlah dari `stock_movements`. **Saldo anggota** = jumlah dari `wallet_transactions`. Boleh ada kolom cache (`stock_on_hand`, `balance`) yang diperbarui **dalam transaksi database yang sama**, tetapi ledger adalah sumber kebenaran.
- Baris ledger **tidak boleh di-update atau di-delete**. Koreksi = baris baru (pembalik atau penyesuaian) dengan alasan.
- Mutasi ledger selalu dalam `DB::transaction` dengan `lockForUpdate()` pada baris dompet/produk. Tolak jika saldo atau stok menjadi negatif (kecuali kebijakan stok negatif diizinkan secara eksplisit).
- Operasi yang menggerakkan uang butuh **idempotency key** (header `Idempotency-Key`) agar permintaan yang dikirim ulang tidak menggandakan transaksi.

### Snapshot
- `sale_items` menyimpan **snapshot** nama, barcode, harga jual, dan harga beli saat transaksi. Perubahan harga produk tidak boleh mengubah transaksi lama.

### API
- Prefix `/api/v1`. JSON. Gunakan **API Resource** dan **Form Request** untuk setiap endpoint.
- Paginasi konsisten; filter dan sort lewat query string.
- Format error seragam: `{ "message": "...", "code": "STOCK_INSUFFICIENT", "errors": { "field": ["..."] } }`. Sediakan `code` yang stabil untuk kasus bisnis. Minimal:
  `STOCK_INSUFFICIENT`, `WALLET_INSUFFICIENT`, `WALLET_EMPTY`, `PIN_INVALID`, `PIN_LOCKED`, `PIN_NOT_SET`, `SHIFT_NOT_OPEN`, `SHIFT_ALREADY_OPEN`, `PAYMENT_TOTAL_MISMATCH`, `PAY_CODE_INVALID`, `PAY_CODE_EXPIRED`, `PAY_CODE_USED`, `PAY_CODE_NOT_OWNER` (kode bukan milik anggota pemesan), `POS_BILL_EXPIRED`, `POS_BILL_CLOSED`, `MEMBER_INACTIVE`, `PERIOD_ALREADY_CONFIRMED`, `IMPORT_ALREADY_COMMITTED`, `RECONCILIATION_MISMATCH`, `ORDER_NOT_CANCELLABLE`, `SUPERVISOR_AUTH_FAILED`.
- Otorisasi lewat **Policy/Gate** per peran. Anggota hanya boleh mengakses data miliknya sendiri.
- Rate limiting pada login, verifikasi PIN, penerbitan/penebusan kode bayar, dan endpoint pembayaran.
- CORS dibatasi ke domain frontend yang dikonfigurasi lewat `.env` (pada deployment satu domain, CORS praktis tidak diperlukan).

### Keamanan
- Validasi input di server untuk semua endpoint. Jangan percaya total/harga dari klien: **hitung ulang di server** dari item dan harga di database.
- Password di-hash (bcrypt/argon). PIN saldo di-hash, dibatasi percobaan (kunci sementara setelah 5 kali salah, berlaku juga untuk PIN yang dimasukkan saat menerbitkan kode bayar atau membayar QR tagihan).
- Kode bayar dibuat dengan generator acak yang aman (CSPRNG), unik di antara kode aktif, dan tidak dapat ditebak berurutan.
- Webhook payment gateway: verifikasi signature, idempotent, dan jangan menandai lunas sebelum status terkonfirmasi dari gateway.
- Jangan menyimpan rahasia di repo. Semua lewat `.env`; sediakan `.env.example`.
- Audit log (siapa, apa, kapan, nilai lama/baru) untuk: perubahan harga, penyesuaian stok, opname, void/retur, penyesuaian saldo, reset PIN, perubahan peran, impor saldo awal, konfirmasi top-up potong gaji, pembatalan pesanan.

## 6. Model data (usulan awal; kritik dan sempurnakan)

| Tabel | Isi utama |
|---|---|
| `users` | akun login; terhubung ke peran |
| `members` | nomor anggota (unik, `SPR-0001`), nama, unit kerja, HP, status (aktif/nonaktif), tanggal bergabung, nominal potong gaji bulanan, `user_id` |
| `categories`, `units` | kategori dan satuan |
| `products` | SKU, nama, kategori, satuan, harga beli, harga jual, status aktif, stok minimum, foto, `tampil_online`, `favorite` (grid cepat di kasir) |
| `product_barcodes` | barcode (unik) → produk; satu produk boleh banyak barcode |
| `suppliers` | data supplier |
| `purchases`, `purchase_items` | pembelian/barang masuk |
| `stock_movements` | produk, tipe, qty (+/-), referensi (polimorfik), alasan, pelaku, waktu |
| `cash_shifts` | kasir, waktu buka/tutup, kas awal, kas seharusnya, kas fisik, selisih |
| `held_carts` | keranjang tertahan per kasir (item + qty + diskon; dihapus saat shift ditutup) |
| `sales`, `sale_items` | nomor struk (unik, berurutan per hari, `TRX-20261210-0001`), kasir, shift, anggota (opsional; terisi otomatis dari kode bayar/QR tagihan atau pesanan), sumber (`kasir`/`online`), subtotal, diskon, total, status |
| `sale_payments` | sale, metode (`cash`, `qris`, `wallet`), jumlah, uang diterima & kembalian (tunai), referensi gateway, referensi kode bayar/QR tagihan |
| `sale_voids`/`sale_returns` | pembatalan/retur beserta alasan dan pemberi otorisasi |
| `wallets` | satu per anggota; `balance` (cache), `pin_hash`, `pin_failed_attempts`, `locked_until` |
| `wallet_transactions` | wallet, tipe (`opening_balance`, `topup_salary`, `purchase`, `refund`, `adjustment`), jumlah (+/-), saldo setelah, referensi, keterangan, `idempotency_key`, pelaku, waktu |
| `wallet_pay_tokens` | kode bayar: kode (12 digit), anggota, dibuat, kedaluwarsa, status (`active`, `claimed`, `used`, `cancelled`, `expired`), kasir/shift yang mengklaim, nominal terklaim, sale |
| `pos_bills` | QR tagihan kasir: kode, kasir/shift, nominal, dibuat, kedaluwarsa, status (`waiting`, `authorized`, `completed`, `cancelled`, `expired`), anggota yang membayar, nominal saldo, sale |
| `salary_topup_batches`, `salary_topup_items` | batch top-up potong gaji per periode (`2026-12`): status (`draft`, `confirmed`), dana diterima, total kredit, total bermasalah, pengunggah, pengonfirmasi; item = anggota + nominal + status valid/bermasalah + alasan |
| `orders`, `order_items` | pesanan online: nomor (`ORD-261210001`), anggota, total, metode bayar (`wallet`, `qris`, `pay_at_store`), status, kode ambil (4 digit), kedaluwarsa pembayaran/reservasi, riwayat status |
| `payments` | pembayaran gateway: provider, status, payload mentah, hasil cek signature |
| `audit_logs` | jejak audit |
| `import_batches` | batch impor (saldo awal, produk) agar idempoten |

Tentukan indeks dan constraint (unique barcode, unique nomor struk, unique kode bayar aktif, foreign key, check qty) dalam rencana.

## 7. Modul dan aturan bisnis

### 7.1 Autentikasi dan peran
- Login admin dan kasir dengan username + password. Prototype menampilkan login kasir sebagai "pilih nama kasir + PIN 4 digit" pada perangkat toko; **tanyakan** apakah ini dipertahankan (mis. PIN kasir hanya sah dari perangkat POS terdaftar) atau diganti username + password.
- Anggota login dengan **nomor anggota + password** (default; OTP bila diputuskan nanti). PIN saldo 6 digit terpisah dari password.
- Kasir: POS, pesanan online (proses & serah terima), produk & stok (baca), shift. Admin: semua. Anggota: data miliknya, katalog, pesanan, saldo, kode bayar.
- **Otorisasi supervisor** untuk void/retur dan diskon di atas batas: kredensial/PIN admin dikirim bersama permintaan, diverifikasi, dan dicatat di audit log.

### 7.2 Produk dan harga
- Barcode unik global. Pencarian produk lewat barcode (tepat) dan nama/SKU (parsial) harus cepat (<200 ms pada 10 ribu produk; beri indeks).
- Perubahan harga tercatat di audit log. Harga online = harga kasir; tidak ada harga khusus anggota (default; konfirmasi).
- Impor produk dari Excel/CSV dengan **pratinjau dan validasi** sebelum commit (kolom: SKU, nama, kategori, satuan, barcode, harga beli, harga jual, stok awal). Stok awal masuk sebagai `stock_movements` bertipe `opening_stock`.
- Validasi (mengikuti prototype): barcode 8–13 digit dan unik, harga jual minimal Rp 100. Produk tidak dihapus, hanya dinonaktifkan.

### 7.3 Stok
- Tipe mutasi: `opening_stock`, `purchase_in`, `sale_out`, `sale_return_in`, `online_reservation`, `reservation_release`, `adjustment`, `stocktake`.
- **Stok tersedia** = stok fisik − reservasi pesanan online yang masih aktif. Katalog anggota dan kasir menampilkan stok tersedia.
- Stok opname: input hitungan fisik → sistem membuat selisih sebagai mutasi `stocktake` dengan alasan; butuh peran admin.
- Peringatan stok menipis berdasar `stok minimum`.

### 7.4 Kasir (POS)
- Kasir harus **membuka shift** (dengan kas awal) sebelum bertransaksi. Tutup shift: sistem menghitung kas seharusnya (kas awal + penjualan tunai − void/retur tunai); kasir mengisi hitungan fisik; selisih tersimpan. Ringkasan shift memuat jumlah transaksi, total per metode (tunai, QRIS, saldo), dan void. Shift yang sudah ditutup tidak dapat diubah. Keranjang tertahan milik kasir dihapus saat shift ditutup.
- Transaksi: item (produk, qty), diskon per transaksi (dan/atau per item; batasi dan catat), **tahan/lanjutkan** keranjang.
- Anggota pada penjualan **tidak dipilih manual oleh kasir**; anggota terisi dari kode bayar/QR tagihan yang dipakai, atau dari pesanan online yang dibayar di toko.
- **Pembayaran campuran**: jumlah semua `sale_payments` harus tepat sama dengan total (untuk tunai, hitung kembalian; kembalian tidak masuk ledger). Paling banyak satu pembayaran saldo per penjualan.
- **Pembayaran saldo**: lihat 7.5 (kode bayar dan QR tagihan). Pengurangan saldo dikerjakan **atomik bersama pembuatan penjualan dan pengurangan stok**; bila salah satu gagal, semuanya dibatalkan.
- QRIS: buat pembayaran lewat gateway; transaksi baru final setelah status `paid` dari gateway. Sediakan status `pending` dan pembatalan.
- Nomor struk unik, berurutan per hari (`TRX-20261210-0001`), aman terhadap konkurensi.
- **Void** (sebelum shift ditutup) dan **retur** (sesudahnya) butuh otorisasi admin dan alasan. Void/retur membalik stok dan pembayaran (tunai dicatat keluar kas; saldo dikembalikan lewat `refund`).
- **Pesanan online "bayar di toko"**: kasir memuat pesanan (daftar pesanan yang menunggu pembayaran di toko) ke layar kasir, item tidak dapat diubah, lalu dibayar seperti penjualan biasa; bila bayar dengan saldo, kode bayar/QR tagihan harus milik anggota pemesan (`PAY_CODE_NOT_OWNER`).
- Endpoint data struk (JSON) yang cukup untuk dicetak frontend: nama koperasi & toko, alamat, nomor struk, waktu, kasir, item, subtotal, diskon, total, metode bayar, uang diterima, kembalian, nama & nomor anggota, **sisa saldo** (bila bayar dengan saldo).

### 7.5 Saldo anggota
- Satu dompet per anggota. Semua perubahan lewat `wallet_transactions` (lihat bagian 5).
- **Keputusan pemilik proyek (final):**
  - Saldo **hanya bertambah** lewat: top-up potong gaji bulanan oleh admin (`topup_salary`), saldo awal migrasi (`opening_balance`), pengembalian pembelian (`refund`), dan **penyesuaian admin** (`adjustment`, wajib alasan, tercatat di audit log).
  - **Tidak ada top-up tunai** (di kasir maupun admin) dan **tidak ada top-up online**. Jangan membuat endpoint untuk keduanya.
  - Saldo **tidak boleh ditarik tunai**; jangan membuat endpoint penarikan/pencairan.
  - Data gaji dan proses pemotongan ada **di luar sistem**; sistem tidak mengakses data gaji.
- **Top-up potong gaji (bulanan, oleh admin)** — mengikuti alur prototype:
  1. Admin memilih periode (bulan; prototype menawarkan 2 bulan lalu s.d. bulan depan).
  2. Unggah CSV dari bagian keuangan, kolom: `periode, no_anggota, nama, unit_kerja, nominal_potong` (pemisah koma atau titik koma; UTF-8, boleh ada BOM). Sistem membuat batch `draft` di tabel staging.
  3. Validasi per baris, alasan bermasalah: nomor anggota tidak dikenal, nominal tidak valid (≤ 0 atau bukan angka), baris ganda (nomor anggota sama), anggota nonaktif, periode berbeda dari yang dipilih. Baris bermasalah **tidak diproses** dan dapat diunduh sebagai CSV untuk diklarifikasi.
  4. **Rekonsiliasi**: jumlah baris valid & bermasalah, total kredit saldo, total bermasalah, dan **dana diterima** koperasi dari instansi (diisi admin). Konfirmasi ditolak bila dana diterima < total kredit saldo.
  5. Admin **konfirmasi** → untuk tiap baris valid dibuat satu `wallet_transactions` bertipe `topup_salary` dengan keterangan "Top-up potong gaji <bulan tahun>".
  6. Batch bersifat **idempotent per periode**: satu periode hanya boleh punya satu batch terkonfirmasi (kecuali batch susulan diberi label eksplisit) dan setelah dikonfirmasi periode **terkunci**. Saldo bertambah **hanya setelah** konfirmasi.
- **Saldo awal dari sistem lama**: endpoint admin (dan/atau artisan command) yang mengimpor CSV (nomor anggota, saldo, tanggal cut-off) ke staging → validasi → rekonsiliasi (total file vs total yang akan dimasukkan) → commit sebagai `opening_balance`. Idempotent berdasar `import_batches`. Koreksi setelahnya hanya lewat `adjustment`.
- **PIN saldo**: dibuat/diganti anggota (verifikasi PIN lama); reset oleh admin dengan audit; verifikasi dibatasi percobaan.
- **Kode bayar (anggota menunjukkan kode, kasir memindai):**
  - Anggota meminta kode dengan **PIN**. Backend memverifikasi PIN, memeriksa anggota aktif dan saldo > 0, lalu menerbitkan kode 12 digit dengan masa berlaku **60 detik** (configurable). Kode aktif lama milik anggota yang sama dibatalkan.
  - Kasir (dengan shift terbuka) **menebus** kode untuk penjualan yang sedang dibayar: backend memvalidasi (ada, aktif, belum kedaluwarsa, anggota aktif, saldo > 0, sesuai pemesan bila pesanan online), lalu mengubah status menjadi `claimed` untuk kasir/shift itu dan mengembalikan anggota (nama, nomor) serta **nominal saldo yang akan dipakai = min(saldo, sisa tagihan)**. Kasir tidak memasukkan PIN.
  - Klaim berlaku terbatas (mis. 5 menit). Saldo **dipotong saat penjualan difinalisasi** (atomik, dengan pemeriksaan saldo ulang di bawah lock); kode berubah menjadi `used`. Bila kasir membatalkan pembayaran, kode menjadi `cancelled` dan saldo tidak berubah.
  - Endpoint status kode untuk aplikasi anggota (polling): `active` → `claimed` ("kasir sedang memproses") → `used` (dengan nomor struk, nominal saldo terpakai, total belanja, sisa saldo) / `cancelled` / `expired`.
  - Satu kode hanya dapat ditebus sekali; dua kasir yang menebus kode sama bersamaan → hanya satu berhasil.
- **QR tagihan kasir (anggota memindai QR di layar kasir):**
  - Kasir membuat tagihan untuk sisa tagihan penjualan yang sedang dibayar (berlaku **5 menit**, configurable). Tagihan lama kasir yang sama yang masih menunggu dibatalkan.
  - Anggota memindai QR → aplikasi mengambil detail tagihan (nama toko, nama kasir, nominal, nominal yang akan dibayar dari saldo = min(saldo, nominal), sisa yang harus dibayar di kasir) → anggota mengonfirmasi dengan **PIN** → status `authorized` beserta anggota dan nominal saldo.
  - Kasir memantau status tagihan (polling). Setelah `authorized`, penjualan difinalisasi seperti kode bayar (saldo dipotong atomik saat finalisasi; sisa tagihan dibayar tunai/QRIS bila ada) → `completed`. Bila kasir membatalkan sebelum finalisasi → `cancelled` dan saldo tidak berubah.
- Anggota keluar/nonaktif yang masih memiliki saldo: **tanyakan** kebijakannya sebelum membuat fitur penutupan akun (karena saldo tidak boleh ditarik tunai). Anggota nonaktif tidak dapat memakai saldo.
- Laporan rekonsiliasi harian: total seluruh saldo anggota (cache) = total seluruh baris ledger.

### 7.6 Pesanan online
- Hanya pengambilan di toko (jam toko dikonfigurasi, mis. setiap hari 07.00–20.00).
- Alur status: `pending_payment` → `paid` → `preparing` → `ready_for_pickup` → `completed`; cabang: `cancelled`, `expired`. Setiap perubahan status dicatat dengan waktunya (riwayat ditampilkan di aplikasi).
- Saat checkout: **reservasi stok** dengan batas waktu (default 30 menit menunggu pembayaran QRIS; configurable). Job terjadwal melepas reservasi yang kedaluwarsa.
- Pembayaran:
  - **Saldo**: PIN di aplikasi anggota; saldo dipotong atomik saat checkout; status langsung `paid`.
  - **QRIS** via gateway; `paid` setelah webhook terverifikasi.
  - **Bayar di toko**: reservasi lebih lama (mis. 2 jam; tanyakan kebijakan); dibayar di kasir (7.4).
- **Kode ambil** 4 digit per pesanan, ditampilkan di aplikasi; kasir/admin mencocokkannya saat serah terima → `completed`.
- Admin/kasir mengubah status `paid` → `preparing` → `ready_for_pickup` → `completed`.
- Saat pesanan `completed`, reservasi dikonversi menjadi `sale_out` dan tercatat sebagai penjualan (sumber: `online`) supaya laporan menyatu dengan kasir.
- Pembatalan (oleh anggota sebelum disiapkan, atau oleh admin dengan alasan) melepas reservasi dan mengembalikan pembayaran sesuai metode (saldo lewat `refund`).

### 7.7 Laporan (endpoint + ekspor CSV/Excel)
- Dashboard admin: penjualan hari ini (jumlah transaksi, termasuk online), anggota aktif, total saldo beredar, stok menipis, pesanan yang perlu disiapkan, grafik penjualan 7/30 hari, transaksi terbaru, produk terlaris.
- Penjualan harian/periode (rentang: hari ini, 7 hari, 30 hari, bulan ini, kustom) per hari, per metode bayar, per kasir (pesanan online dihitung sebagai "kanal online"), laba kotor, produk terlaris.
- Stok saat ini dan stok menipis, kartu stok per produk, rekap shift, saldo anggota & mutasi per anggota, riwayat batch potong gaji, rekonsiliasi saldo, pesanan online.
- Ekspor CSV: UTF-8, pemisah koma, waktu WIB.
- Unduhan Excel (`format=xlsx`) dan PDF (`format=pdf`) untuk semua laporan dan daftar yang bisa diekspor, termasuk simpan pinjam. Keduanya berkop koperasi, berisi ringkasan dan total, dan siap cetak A4 (lihat ASUMSI, kontrak 0.15.0).

### 7.8 Backup dan operasional
- Backup database otomatis harian (spatie/laravel-backup atau `mysqldump` terjadwal) dengan retensi dan panduan restore yang diuji.
- Endpoint `/api/v1/health`. Log terstruktur. Panduan deployment singkat (VPS, Nginx yang juga menyajikan frontend statis, PHP-FPM, supervisor/queue, cron scheduler, SSL).

## 8. Test (wajib)

Tulis test **bersama** implementasi, bukan sesudahnya. Minimal:
- Pembayaran campuran: total tidak cocok ditolak; kembalian benar; maksimal satu pembayaran saldo
- **Kode bayar**: PIN salah saat menerbitkan (dan terkunci setelah 5 kali); kode kedaluwarsa ditolak; kode dipakai ulang ditolak; menerbitkan kode baru membatalkan kode lama; **dua kasir menebus kode yang sama bersamaan → hanya satu berhasil**; pembatalan kasir mengembalikan kode ke `cancelled` tanpa memotong saldo; kode bukan milik pemesan ditolak
- **QR tagihan**: PIN salah; tagihan kedaluwarsa/dibatalkan tidak bisa dibayar; saldo kurang → nominal saldo = seluruh saldo dan sisa harus dibayar metode lain; saldo berubah di antara otorisasi dan finalisasi → finalisasi gagal dengan `WALLET_INSUFFICIENT` tanpa efek samping
- Pembayaran saldo: **dua permintaan bersamaan** tidak membuat saldo/stok negatif atau ganda
- Idempotency key: permintaan sama dua kali → satu transaksi
- Void/retur membalik stok dan saldo dengan benar
- Reservasi stok online: kedaluwarsa, pelepasan, tidak oversell saat dua pembeli berebut stok terakhir
- Webhook gateway: signature salah ditolak; webhook ganda tidak menggandakan pembayaran
- Impor saldo awal: idempoten, rekonsiliasi gagal jika total tidak cocok
- Top-up potong gaji: setiap jenis baris bermasalah terdeteksi; batch periode yang sama dua kali tidak menggandakan saldo; saldo tidak bertambah sebelum konfirmasi; konfirmasi ditolak bila dana diterima < total kredit
- **Tidak ada jalur API yang menambah saldo** selain `topup_salary`, `opening_balance`, `refund`, dan `adjustment` admin; **tidak ada jalur yang mengurangi saldo** selain pembelian dan `adjustment` admin
- Otorisasi: anggota tidak bisa melihat data/kode/pesanan anggota lain; kasir tidak bisa mengakses fungsi admin
- Tutup shift: perhitungan kas seharusnya dan selisih; keranjang tertahan terhapus

## 9. Milestone

Kerjakan **berurutan**; setiap milestone punya rencana → persetujuan → implementasi → test → ringkasan.

| # | Milestone | Selesai bila |
|---|---|---|
| M0 | Fondasi: proyek Laravel, `.env.example`, Pint/Larastan/Pest, Sanctum (SPA), peran, audit log, format error, OpenAPI terbit, CI sederhana | Test hijau, `openapi.json` terbit, README menjelaskan cara menjalankan |
| M1 | Anggota, produk, kategori, satuan, barcode, impor produk | CRUD + impor dengan pratinjau + test |
| M2 | Stok: mutasi, supplier, pembelian, opname, stok menipis | Stok = jumlah mutasi; test konsistensi |
| M3 | POS inti: shift, penjualan, tahan keranjang, diskon, tunai, struk, void/retur, tutup kasir | Alur penuh kasir tunai lolos test |
| M4 | Saldo anggota: ledger, PIN, **kode bayar**, **QR tagihan kasir**, pembayaran campuran, impor saldo awal, penyesuaian admin, rekonsiliasi | Test konkurensi, kedaluwarsa, dan idempotensi lolos |
| M5 | Payment gateway (sandbox): QRIS kasir dan pesanan, webhook, status pending/paid | Webhook aman dan idempotent |
| M6 | Pesanan online: katalog anggota, keranjang→pesanan, reservasi, status, kode ambil, pembayaran, bayar di toko lewat kasir | Tidak ada oversell di test |
| M7 | Top-up potong gaji: impor batch bulanan, validasi, rekonsiliasi, konfirmasi, riwayat batch | Batch idempotent per periode; saldo bertambah hanya setelah konfirmasi |
| M8 | Laporan & dashboard, ekspor, backup, panduan deployment, hardening | Semua laporan terverifikasi dengan data uji |

Catatan: frontend (prototype yang dikembangkan) bekerja dengan mock dari `openapi.json`. Terbitkan kontrak endpoint sedini mungkin per milestone agar frontend tidak menunggu implementasi.

## 10. Keputusan terbuka (jawab sebelum milestone terkait)

1. MySQL atau PostgreSQL? (default: MySQL)
2. Payment gateway: Midtrans atau Xendit?
3. ~~Sumber top-up~~ **Diputuskan: hanya potong gaji bulanan oleh admin (impor batch); tanpa top-up tunai dan online**
4. Apakah ada barang curah (qty desimal)?
5. Apakah kebijakan stok boleh negatif di kasir? (default: tidak)
6. Login anggota: nomor anggota + password (default) atau OTP?
7. Login kasir: pilih nama + PIN di perangkat POS (seperti prototype) atau username + password?
8. ~~Penarikan tunai~~ **Diputuskan: tidak boleh.** Sisa pertanyaan: kebijakan saldo anggota yang keluar, dan apakah pengurus sudah memeriksa ketentuan hukum untuk saldo titipan
9. Pesanan "bayar di toko": durasi reservasi dan sanksi bila tidak diambil; batas waktu pengambilan pesanan yang sudah dibayar
10. Masa berlaku kode bayar (default 60 detik) dan QR tagihan (default 5 menit); apakah perlu batas nominal per kode bayar
11. Batas diskon kasir tanpa otorisasi admin

## 11. Larangan

- Jangan memakai float untuk uang. Jangan menyimpan saldo/stok tanpa ledger. Jangan meng-update atau menghapus baris ledger.
- Jangan mempercayai total, harga, nominal saldo, atau status pembayaran dari klien.
- Jangan membuat fitur penarikan tunai saldo, top-up tunai, atau top-up online.
- Jangan meminta atau memverifikasi PIN anggota di endpoint kasir; PIN hanya dimasukkan anggota di aplikasinya.
- Jangan membuat fitur di luar tahap 1. Jangan menyentuh database produksi.
- Jangan mengubah kontrak API yang sudah dipakai frontend tanpa memberi tahu dan memperbarui `openapi.json` serta `docs/CHANGELOG-API.md`.

## 12. Simpan pinjam (tahap 1 sejak 2026-12-12; semula tahap 2, keputusan pemilik proyek 2026-12-11)

Proses lengkap untuk pengurus dan admin: `docs/SIMPAN-PINJAM.md`.

Backend dibuat untuk memenuhi layar simpan pinjam di prototype frontend (`/admin/simpan-pinjam`, tab simpan pinjam di detail anggota, `/app/simpan-pinjam`, `/app/simpan-pinjam/ajukan`). Simpan pinjam **terpisah total dari saldo belanja**: tidak ada jalur yang memindahkan dana antara simpanan/pinjaman dan `wallets`.

### Keputusan
- **Aturan dapat berubah.** Rumusnya dibuat sekarang; angkanya (simpanan pokok, simpanan wajib, bunga, biaya admin, tenor, plafon, minimum, pembulatan) diatur lewat konfigurasi. Pinjaman menyalin bunga dan biaya admin saat diajukan.
- **Simpanan pokok** anggota baru tercatat saat admin mendaftarkan anggota. Simpanan anggota lama (pokok, wajib, sukarela) masuk lewat **impor CSV** dengan pratinjau dan total kontrol.
- **Simpanan tidak dapat ditarik** (pokok, wajib, maupun sukarela). Setoran yang salah catat dikoreksi dengan baris pembalik.
- **Pencairan pinjaman dicatat saja** (metode transfer/tunai + referensi); dana dikirim di luar sistem. Yang menyetujui hanya admin.
- **Pinjaman berjalan dari sistem lama dimigrasi** lewat impor CSV.
- **Pelunasan dipercepat** tersedia: sisa pokok + bunga angsuran menunggak + bunga sejumlah angsuran berikutnya yang dapat dikonfigurasi.

### Milestone
| # | Milestone | Selesai bila |
|---|---|---|
| M9a | Simpanan (ledger, pokok pendaftaran, setoran sukarela, koreksi), pinjaman (aturan, simulasi, pengajuan, persetujuan/pencairan, angsuran tunai, tunggakan, pelunasan dipercepat), impor simpanan awal dan pinjaman lama | Ledger = cache; tidak ada jalur ke saldo belanja; test konkurensi dan idempotensi lolos |
| M9b | Potong gaji simpan pinjam: daftar potongan (simpanan wajib + angsuran) ke bagian keuangan, unggah realisasi, rekonsiliasi per anggota, posting sekali per periode | Posting idempotent per periode; angsuran gagal potong menjadi tunggakan |
