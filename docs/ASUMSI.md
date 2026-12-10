# Asumsi dan Keputusan (Backend)

Catatan asumsi dan keputusan untuk repo API. Catatan prototype frontend dipindahkan ke `docs/referensi/ASUMSI-prototype.md` dan **tidak berlaku** untuk backend bila bertentangan dengan `docs/spec.md` (contoh: top-up tunai ada di prototype, tetapi dilarang di backend).

## Struktur dokumen (2026-12-10)
- `docs/spec.md` = spesifikasi backend (sebelumnya `docs/produksi/PROMPT_BACKEND_TAHAP1.md`).
- Spesifikasi dan asumsi prototype, serta prompt frontend, dipindahkan ke `docs/referensi/` sebagai rujukan perilaku saja.
- `claude.md` diganti nama menjadi `CLAUDE.md`.

## Milestone 0 (disetujui pemilik proyek, 2026-12-10)
- **Laravel 13.46** dengan **PHP 8.3**.
- **Database: MySQL 8.4 LTS** untuk CI dan produksi.
  - Mesin pengembangan saat ini hanya punya MySQL 9.1 dan MariaDB 11.5 (WAMP). Pengembangan lokal memakai MySQL 9.1, sedangkan CI memakai 8.4 sebagai acuan.
  - Hindari fitur yang hanya ada di MySQL 9.
- **Test memakai MySQL** (`koperasi_test`), bukan SQLite, karena test konkurensi pada M3/M4 butuh `lockForUpdate()`.
- **Dependensi yang disetujui:** `laravel/sanctum` (via `install:api`), `spatie/laravel-permission`, `dedoc/scramble`, `pestphp/pest`, `pestphp/pest-plugin-laravel`, `larastan/larastan`. Paket `laravel/pao` ikut dari skeleton Laravel 13; paket ini hanya merapikan keluaran test.
- **Larastan level 8.** Yang dianalisis: `app`, `bootstrap/app.php`, `database`, dan `routes`.
  - `tests` tidak dianalisis karena PHPStan tidak memahami `$this` di closure Pest tanpa plugin tambahan.
  - `config` tidak dianalisis karena isinya bawaan skeleton yang memakai `env()`.
- **Login:** satu endpoint `username` + `password` untuk semua peran. Username anggota = nomor anggota (mis. `SPR-0001`). Cara login kasir (PIN di perangkat POS) belum diputuskan; lihat keputusan terbuka #7 di spesifikasi.
- **Respons login:**
  - Kredensial salah dan username tidak dikenal memberi respons yang sama: 401 `INVALID_CREDENTIALS`.
  - Akun nonaktif mendapat 403 `ACCOUNT_INACTIVE`, tetapi hanya bila passwordnya benar.
  - Login dibatasi 5 percobaan per menit per kombinasi username + IP.
- **Token API (personal access token) tidak dibuat.** Migrasinya dihapus. Spesifikasi menyiapkannya nanti untuk aplikasi mobile.
- **Tabel `password_reset_tokens` dihapus.** Belum ada reset password lewat email; reset akan dilakukan admin.
- **Kode error tambahan** di luar daftar spesifikasi:
  - Kode umum: `VALIDATION_FAILED`, `UNAUTHENTICATED`, `FORBIDDEN`, `NOT_FOUND`, `METHOD_NOT_ALLOWED`, `CSRF_TOKEN_MISMATCH`, `TOO_MANY_REQUESTS`, `SERVICE_UNAVAILABLE`, `HTTP_ERROR`, `SERVER_ERROR`.
  - Kode auth: `INVALID_CREDENTIALS`, `ACCOUNT_INACTIVE`.
- **Error 500** tidak menampilkan detail bila `APP_DEBUG=false`.
- **Audit log** memakai tabel dan service sendiri (`App\Services\AuditLogger`), tanpa paket tambahan.
  - Barisnya tidak dapat diubah atau dihapus lewat model.
  - Kunci di tingkat database (trigger) belum dibuat; akan ditinjau bersama ledger di M4.
  - Proses sistem tercatat dengan `user_id` kosong.
- **Admin pertama** dibuat oleh seeder dari `ADMIN_USERNAME`, `ADMIN_NAME`, dan `ADMIN_PASSWORD`. Seeder menolak berjalan bila password kosong.
- **Health check** (`GET /api/v1/health`) dimajukan dari M8 ke M0 sebagai uji asap. Route `/up` bawaan Laravel dihapus agar tidak ada dua endpoint health.
- **Server di `openapi.json`** selalu diekspor dengan `APP_URL=http://localhost:8000` (`composer openapi`), supaya hasil ekspor sama di semua mesin dan CI.
- **Frontend tidak ada di repo ini.** File Vite, `package.json`, dan halaman `welcome` dari skeleton dihapus. Laravel tidak menyajikan halaman web selain `/sanctum/csrf-cookie` dan `/docs/api` (lokal).
- **Nama cookie sesi:** `koperasi_session`.

## Milestone 1 — anggota, produk, impor (disetujui pemilik proyek, 2026-12-10)

Keputusan yang disetujui:
- **Tabel `stock_movements` dimajukan ke M1**, hanya untuk tipe `opening_stock` dari impor. Tipe lain menyusul di M2/M3. `products.stock_on_hand` adalah cache yang hanya diubah oleh `App\Services\StockLedger`; stok tidak boleh negatif (`STOCK_INSUFFICIENT`).
- **Impor hanya CSV.** Tidak ada dependensi xlsx; admin menyimpan dari Excel sebagai CSV.
- **Akun anggota baru** mendapat password sementara acak (10 karakter) yang ditampilkan sekali di respons, lalu wajib diganti saat login pertama (`must_change_password`).
- **Impor anggota masuk M1.**
- **Unit kerja** adalah tabel master yang dikelola admin.
- **SKU wajib dan unik.**

Keputusan tambahan saat implementasi:
- **Penyimpangan dari rencana: anggota hasil impor tidak diberi password.** Hash bcrypt untuk 1.000 baris terlalu lambat dalam satu permintaan. Akun dibuat dengan `password = NULL` dan tidak dapat login sampai admin memakai reset password (`account.has_password` di respons anggota menunjukkan statusnya).
- **Nomor anggota** `SPR-` + minimal 4 digit, diambil dari tabel `sequences` dengan kunci baris. Baris urutan dibuat lewat migration, karena membuatnya saat pertama dipakai memicu deadlock MySQL (terbukti oleh test konkurensi). Impor dengan nomor eksplisit menaikkan urutan ke nomor tertinggi di berkas, sehingga nomor otomatis berikutnya tidak bentrok. Celah nomor (mis. `SPR-0008`–`SPR-0049`) dibiarkan.
- **Username anggota = nomor anggota**, tidak dapat diubah. Nama akun mengikuti nama anggota.
- **Menonaktifkan anggota** menonaktifkan akunnya dan menghapus sesi database miliknya (berlaku bila `SESSION_DRIVER=database`).
- **Kategori, satuan, dan unit kerja yang belum ada dibuat otomatis saat impor**; yang nonaktif ditolak.
- **Impor produk hanya membuat produk baru.** SKU atau barcode yang sudah ada ditolak; perubahan harga massal belum didukung.
- **Commit memvalidasi ulang.** Bila baris yang valid saat pratinjau kini tidak valid (mis. SKU sudah dibuat orang lain), commit ditolak dengan `IMPORT_STALE` (409) dan tidak ada yang disimpan; admin mengunggah ulang. Baris yang sejak awal tidak valid dilewati.
- **`POST /products` tidak menetapkan stok awal.** Stok awal hanya lewat impor; penyesuaian stok menyusul di milestone stok.
- **Lookup barcode mengembalikan produk nonaktif** beserta `is_active`, agar kasir mendapat pesan yang jelas; penolakan penjualan produk nonaktif diatur di POS (M3).
- **Pencarian produk** (`q`): nama mengandung teks, awalan SKU, atau barcode tepat. Test memastikan di bawah 200 ms untuk 10.000 produk di MySQL lokal.
- **Foto produk** satu per produk, JPG/PNG/WebP maksimal 2 MB, di disk `public`. Mengganti foto menghapus berkas lama.
- **Tidak ada hapus** untuk master data, anggota, dan produk; dinonaktifkan dengan `is_active`/status.
- **Perubahan harga produk, barcode, status anggota, reset password, dan commit impor** dicatat di audit log.
- **Pesan validasi berbahasa Indonesia** ditulis sendiri di `lang/id/validation.php` untuk aturan yang dipakai, tanpa paket tambahan.
- **Kasir** dapat membaca produk dan master data; tidak dapat mengubah. Anggota hanya dapat melihat data anggotanya sendiri.

## Milestone 2 — stok (disetujui pemilik proyek, 2026-12-10)

Keputusan yang disetujui:
- **Tidak ada barang curah** (keputusan terbuka #4). Jumlah stok selalu bilangan bulat.
- **Stok tidak boleh negatif** (keputusan terbuka #5). Semua mutasi yang membuat stok negatif ditolak dengan `STOCK_INSUFFICIENT`.
- **Harga beli produk = harga beli terakhir.** Setiap pembelian dengan `unit_cost` berbeda memperbarui `products.purchase_price` dan mencatat `product.price_changed` di audit log. Laba kotor nanti memakai snapshot harga beli di `sale_items` (M3).
- **Hutang ke supplier tidak dicatat.** Pembelian hanya mencatat barang masuk, nomor faktur, dan total.
- **Pembelian langsung final.**
  - Tidak bisa diedit; koreksi lewat void yang membuat mutasi pembalik bertipe `purchase_void` (tipe tambahan di luar daftar spesifikasi).
  - Void ditolak dengan `STOCK_INSUFFICIENT` bila stok sudah terpakai. Harga beli produk tidak dikembalikan saat void.
- **Opname menerapkan selisih, bukan hitungan.** Stok sistem disimpan saat hitungan diisi; saat konfirmasi yang diterapkan adalah `hitungan − stok sistem saat dihitung`. Penjualan setelah barang dihitung tetap tercatat.

Keputusan tambahan saat implementasi:
- **Nomor dokumen harian** `PB-YYYYMMDD-0001` (pembelian) dan `OPN-YYYYMMDD-0001` (opname).
  - Hari mengikuti `config('koperasi.timezone')` = Asia/Jakarta.
  - Baris urutan harian dibuat di luar transaksi (`NumberSequence::daily`), baru dikunci di dalamnya, untuk menghindari deadlock. Pola ini dipakai lagi untuk nomor struk di M3.
- **Tanggal dari klien** (`purchased_on`, filter `from`/`to`) berarti tanggal di zona waktu toko. Batas "tidak boleh di masa depan" memakai tanggal WIB.
- **Harga beli satuan di pembelian minimal Rp 1.** Barang bonus (gratis) dicatat lewat penyesuaian stok, agar harga beli produk tidak menjadi 0.
- **Satu produk hanya satu baris per pembelian dan per opname.**
- **Penyesuaian stok** punya kategori alasan (`damaged`, `expired`, `lost`, `correction`, `other`) dan keterangan wajib. Penyesuaian disimpan di tabel `stock_adjustments` sebagai dokumen sumber mutasi.
- **Opname tidak memuat daftar produk otomatis.** Admin mengisi hitungan per produk (maks. 500 per permintaan); mengisi ulang menimpa hitungan lama, `null` menghapus produk dari opname.
- **Konfirmasi opname atomik:** bila satu selisih membuat stok negatif, seluruh konfirmasi ditolak dan opname tetap `draft`.
- **Kunci baris:** layanan stok mengunci baris produk lebih dulu (berurutan id) sebelum menulis baris lain yang merujuk produk. Insert dengan foreign key ke produk mengambil shared lock, dan menaikkannya ke exclusive lock memicu deadlock (terbukti oleh test konkurensi).
- **`stock_available`** di respons produk untuk sementara sama dengan `stock_on_hand`; pengurangan reservasi pesanan online mulai M6.
- **Stok menipis** = stok minimum > 0 dan stok ≤ stok minimum. Produk dengan stok minimum 0 tidak pernah dianggap menipis.
- **`php artisan stock:check`** membandingkan `stock_on_hand` dengan jumlah mutasi dan keluar dengan kode gagal bila ada selisih. Hanya membaca; tidak memperbaiki apa pun.
- **Referensi mutasi** memakai nama pendek (`import_batch`, `purchase`, `stock_adjustment`, `stocktake`) lewat morph map Laravel. Kelas lain di audit log tetap memakai nama kelas.
- **Supplier, pembelian, kartu stok, penyesuaian, dan opname khusus admin.** Kasir hanya membaca produk.

## Milestone 3 — kasir (disetujui pemilik proyek, 2026-12-11)

Keputusan yang disetujui:
- **Login kasir** (keputusan terbuka #7): username + password yang sudah ada. PIN kasir per perangkat tidak dibuat.
- **Batas diskon tanpa otorisasi** (keputusan terbuka #11): 10% dari subtotal, diatur `POS_MAX_DISCOUNT_PERCENT`. Diskon tepat di batas tidak butuh otorisasi.
- **Otorisasi supervisor:** username + password admin dikirim bersama permintaan (`supervisor`). Bila pemrosesnya admin, otorisasi terpenuhi otomatis. PIN anggota tidak pernah diminta di endpoint kasir.
- **M3 hanya tunai.** Tabel `sale_payments` sudah menampung `wallet` dan `qris`; penjualan langsung `completed`. Status menunggu bayar QRIS diputuskan di M5.
- **Diskon hanya per transaksi** (nominal atau persen). Persen dibulatkan ke bawah ke rupiah. Diskon dibagi ke item secara proporsional (dibulatkan ke bawah, sisa rupiah ke baris dengan pecahan terbesar) dan disimpan di snapshot item.
- **Void dan retur hanya untuk seluruh transaksi.** Retur sebagian ditunda.
  - Void: hanya selama shift penjualan masih terbuka; tunai keluar dari shift penjualan itu.
  - Retur: dalam 7 hari (`POS_RETURN_DAYS`); tunai keluar dari shift terbuka milik pemroses, sehingga pemroses retur harus punya shift terbuka.
- **Kas seharusnya** = kas awal + tunai masuk dari penjualan shift itu − tunai keluar untuk void/retur yang diproses di shift itu. Penjualan yang di-void di shift yang sama saling meniadakan.
- **Kasir dan admin bisa berjualan,** masing-masing dengan shiftnya. Admin boleh menutup shift kasir lain yang ditinggal; setiap penutupan shift tercatat di audit log (`shift.closed`, dengan penanda `closed_by_other`).
- **Produk nonaktif tidak bisa dijual;** stok tetap tidak boleh negatif.
- **Keranjang tertahan** disimpan di server, maks. 10 per kasir, hanya produk + jumlah + diskon. Harga dihitung ulang saat dilanjutkan. Semua keranjang di shift itu dihapus saat shift ditutup.
- **Identitas toko di struk** dari `.env` (`STORE_*`).

Keputusan tambahan saat implementasi:
- **`Idempotency-Key` wajib** untuk `POST /sales`, `/void`, dan `/return` (8–100 karakter). Key berlaku per pengguna.
  - Penjualan: key sama + isi sama → penjualan lama dikembalikan (200, header `Idempotent-Replayed: true`); key sama + isi berbeda → `IDEMPOTENCY_KEY_REUSED` (422). Isi dibandingkan lewat sidik SHA-256 item, diskon, dan pembayaran.
  - Void/retur: pengulangan oleh pengguna yang sama dengan key dan jenis sama mengembalikan hasil lama; selain itu `SALE_ALREADY_REVERSED` (409).
- **Sumber penjualan** bernilai `kasir` sesuai spesifikasi (rencana sempat menyebut `pos`).
- **Kasir boleh melihat semua penjualan,** bukan hanya miliknya, karena retur bisa untuk transaksi kasir lain. Kasir hanya bisa meminta void penjualannya sendiri. Shift tetap privat: kasir hanya melihat shift miliknya.
- **Retur tetap boleh walau shift penjualan masih terbuka;** uangnya tetap keluar dari shift pemroses.
- **Snapshot item** menyimpan SKU, nama, satuan, harga jual, harga beli, jumlah, diskon teralokasi, dan total. Barcode yang dipindai tidak disimpan (rencana sempat menyebutnya); kasir mengirim `product_id`.
- **Batas satu transaksi:** maks. 100 baris, 9.999 per baris, subtotal maks. Rp 1 miliar. Batas subtotal menjaga perkalian alokasi diskon tetap dalam bilangan bulat 64-bit.
- **Satu tabel `sale_reversals`** untuk void dan retur (spesifikasi menyebut `sale_voids`/`sale_returns`), maksimal satu per penjualan. Mutasi stok pembaliknya bertipe `sale_return_in` dengan referensi `sale_reversal`.
- **Kegagalan otorisasi admin** dicatat di audit log (`supervisor.auth_failed`, tanpa password) dan dibatasi 5 kali per menit per pemohon (`TOO_MANY_REQUESTS`, 429). Diskon yang diotorisasi dicatat sebagai `sale.discount_authorized`; void/retur sebagai `sale.voided`/`sale.returned`.
- **Rate limit** 60 permintaan per menit per pengguna untuk membuat penjualan, void, dan retur.
- **Penguncian:** setiap penulisan yang memengaruhi kas shift mengunci baris shift lebih dulu, lalu penjualan, lalu produk berurutan id. Satu shift terbuka per pengguna dijaga kolom unik `open_user_id` (kolom terhitung).
- **Shift yang sudah ditutup** tidak bisa diubah (dijaga model dan CHECK). Penjualan, item, pembayaran, dan pembalikan tidak bisa diubah atau dihapus; satu-satunya perubahan penjualan adalah status `completed` → `voided`/`returned`.

## Belum diputuskan / diketahui terbuka
- **Pesan validasi** baru diterjemahkan untuk aturan yang dipakai sampai M1. Frontend tetap sebaiknya memakai `code` dan nama field, bukan teks pesan.
- **Sesi anggota nonaktif** hanya dicabut bila `SESSION_DRIVER=database`. Pilihan driver sesi produksi perlu diputuskan.
- **Error bisnis per endpoint** (mis. `INVALID_CREDENTIALS`) ditulis di deskripsi endpoint di `openapi.json`, belum sebagai respons terstruktur, karena Scramble tidak dapat membaca status dinamis `BusinessException`.
