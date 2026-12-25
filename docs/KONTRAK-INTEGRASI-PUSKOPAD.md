# Kontrak integrasi API bridging Koperasi RS Tk.II dr. Soepraoen untuk PUSKOPAD

Dokumen ini untuk tim teknis PUSKOPAD yang membangun pemanggil (klien) API bridging. Kontrak versi **0.8.1**.

Rujukan resmi:
- skema lengkap setiap endpoint: `docs/bridging-openapi.json` (OpenAPI 3.1), juga tersedia interaktif di `https://dev.koperasi.example/docs/bridging` (hanya instans dev);
- riwayat perubahan: `docs/CHANGELOG-BRIDGING.md`;
- contoh klien PHP untuk semua data: `docs/contoh/klien-bridging.php`.

Domain di dokumen ini masih contoh (`koperasi.example`); alamat sebenarnya diberikan koperasi bersama token.

## 1. Ringkasan

- API **baca-saja** (hanya `GET`), JSON UTF-8.
- Uang berupa integer rupiah. Waktu dalam ISO 8601 UTC (`2026-12-22T03:00:00Z`). Tanggal tanpa jam berupa `YYYY-MM-DD`.
- Data saat ini: anggota, master pangkat, master satker, simpanan (saldo dan mutasi), pinjaman (beserta jadwal dan pembayaran), daftar potongan gaji, dan toko (laporan bulanan, persediaan, transaksi, kredit belanja).
- Perubahan yang merusak kontrak hanya lewat `/api/bridging/v2`. Field baru bisa ditambahkan di v1, jadi **abaikan field yang tidak dikenal**.

## 2. Lingkungan

| | Dev / sandbox | Prod |
|---|---|---|
| Base URL | `https://dev.koperasi.example/api/bridging/v1` | `https://koperasi.example/api/bridging/v1` |
| Data | sintetis (50 anggota fiktif beserta simpanan, pinjaman, potong gaji, dan transaksi toko), bisa direset kapan saja | data koperasi |
| Token | diawali `<id>|rstdev_` | diawali `<id>|rstprod_` |
| IP pemanggil | semua IP diterima | hanya IP server PUSKOPAD yang didaftarkan |
| `GET /ping` → `environment` | `sandbox` | `production` |

Token dev tidak berlaku di prod, begitu pula sebaliknya. Periksa `environment` dari `GET /ping` saat aplikasi PUSKOPAD mulai berjalan, agar tidak salah lingkungan.

Saat sandbox direset, semua data dev diganti dan token sandbox lama tidak berlaku lagi. Koperasi akan mengirim token baru. Reset biasanya dilakukan di awal bulan, karena daftar potongan yang sudah diposting hanya tersedia untuk satu bulan sebelum reset.

## 3. Autentikasi dan pembatasan

Setiap permintaan wajib membawa header:

```
Authorization: Bearer <token>
Accept: application/json
```

- Kirim token **utuh**, termasuk bagian `<id>|` di depannya.
- Token punya **cakupan**. Saat ini yang dipakai: `members` (anggota dan master), `savings` (simpanan), `loans` (pinjaman), `deductions` (daftar potongan), dan `store` (toko). `GET /ping` tidak butuh cakupan.
- Token punya **masa berlaku** (bawaan 365 hari); lihat `token_expires_at` di `GET /ping`.
- Di prod, permintaan hanya diterima dari IP yang didaftarkan koperasi.
- Batas permintaan: **60 per menit per klien**. Bila terlewati, server menjawab 429 dengan header `Retry-After` (detik).
- Panggilan yang ditolak (401, 403, 503) juga dibatasi 60 per menit **per alamat IP**. Sesudah itu semua panggilan dari IP itu dijawab 429 sampai `Retry-After` habis, termasuk yang tokennya sah. Jangan mengulang panggilan 401 dan 403 secara otomatis.
- Header `X-Request-Id` boleh dikirim (8–64 karakter: huruf, angka, `.`, `-`, `_`); server mengembalikannya di respons. Tanpa header itu, server membuat ID sendiri. **Sertakan nilai ini saat melaporkan masalah.**

## 4. Endpoint

| Endpoint | Cakupan | Isi |
|---|---|---|
| `GET /ping` | — | `client`, `environment`, `scopes`, `token_expires_at`, `server_time`, `api_version` |
| `GET /members` | `members` | daftar anggota, sinkron bertahap (§5). Filter `membership_status` |
| `GET /members/{member_number}` | `members` | satu anggota menurut NRP |
| `GET /master/ranks` | `members` | semua pangkat, termasuk yang nonaktif |
| `GET /master/satkers` | `members` | semua satker, termasuk yang nonaktif |
| `GET /savings/balances` | `savings` | saldo simpanan per anggota, saat ini atau per tanggal (`as_of`) |
| `GET /savings/transactions` | `savings` | mutasi simpanan, sinkron bertahap (§5). Filter `member_number`, `kind` |
| `GET /loans` | `loans` | pinjaman yang sudah cair, sinkron bertahap (§5). Filter `status`, `member_number` |
| `GET /loans/{number}/installments` | `loans` | jadwal angsuran satu pinjaman |
| `GET /loan-installments` | `loans` | angsuran semua pinjaman saat ini. Filter `overdue`, `loan_number` |
| `GET /loan-payments` | `loans` | pembayaran pinjaman, sinkron bertahap (§5). Filter `loan_number` |
| `GET /deductions?period=YYYY-MM` | `deductions` | daftar potongan gaji per anggota satu periode, beserta realisasinya bila sudah diposting |
| `GET /store/monthly?period=YYYY-MM` | `store` | rekap bulanan toko |
| `GET /store/member-purchases?period=YYYY-MM` | `store` | rekap belanja per anggota |
| `GET /store/products-sold?period=YYYY-MM` | `store` | barang terjual |
| `GET /store/purchases?period=YYYY-MM` | `store` | riwayat pembelian barang (kulakan) |
| `GET /store/stocktakes?period=YYYY-MM` | `store` | riwayat stok opname per barang |
| `GET /store/stock` | `store` | persediaan barang aktif saat ini |
| `GET /store/sales` | `store` | transaksi penjualan, sinkron bertahap (§5). Filter `status`, `member_number` |
| `GET /store/credits` | `store` | kredit belanja, sinkron bertahap (§5). Filter `status`, `member_number` |
| `GET /store/credits/{number}/installments` | `store` | jadwal angsuran satu kredit |
| `GET /store/credit-installments` | `store` | angsuran semua kredit belanja saat ini. Filter `overdue`, `credit_number` |
| `GET /store/credit-payments` | `store` | pembayaran kredit belanja, sinkron bertahap (§5). Filter `credit_number` |
| `GET /store/credit-limits` | `store` | limit kredit belanja per anggota saat ini |

**Field anggota**

| Field | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID anggota di RST; tetap walau NRP diubah. **Pakai ini sebagai kunci.** |
| `member_number` | string | NRP/NIP/No Anggota USIPA (8–18 digit) |
| `usipa_customer_id` | string\|null | ID Pelanggan USIPA; null bila belum diisi koperasi |
| `name` | string | |
| `rank_id`, `rank` | integer\|null, string\|null | pangkat; cocokkan dengan `GET /master/ranks` |
| `satker_id`, `satker` | integer\|null, string\|null | satuan kerja; cocokkan dengan `GET /master/satkers` |
| `work_unit` | string | unit kerja internal RST |
| `membership_status` | string | `active`, `mutation` (mutasi), `retired` (pensiun), `deceased` (meninggal) |
| `account_status` | string | `active` / `inactive`: akun RST boleh dipakai atau tidak |
| `phone` | string\|null | |
| `joined_at` | `YYYY-MM-DD` | tanggal masuk |
| `updated_at` | ISO 8601 UTC | waktu perubahan terakhir |

Email, alamat, tempat/tanggal lahir, jenis kelamin, dan agama tidak disimpan di RST, jadi tidak dikirim.

Mengganti nama pangkat atau satker tidak mengubah `updated_at` anggota. Ambil ulang kedua master di setiap sinkron (datanya kecil), lalu tampilkan nama dari master menurut `rank_id`/`satker_id`.

Mengganti nama unit kerja (`work_unit`) juga tidak mengubah `updated_at`, dan tidak ada master untuk unit kerja. Bila kolom ini dipakai, sinkronkan ulang semua anggota tanpa `updated_since` secara berkala, misalnya sebulan sekali.

**Saldo simpanan** (`GET /savings/balances`)

| Field | Tipe | Keterangan |
|---|---|---|
| `member_id`, `member_number`, `usipa_customer_id`, `name` | | data anggota, sama dengan `GET /members` |
| `pokok`, `wajib`, `sukarela` | integer | saldo per jenis simpanan (rupiah) |
| `total` | integer | jumlah ketiganya |
| `usipa_limit` | integer | Limit USIPA: plafon pinjaman yang dihitung dari `total` menurut aturan koperasi saat ini |

- Semua anggota ikut, termasuk yang sudah keluar dan yang saldonya 0. Filter `membership_status`.
- Tanpa `as_of`: saldo saat ini. Dengan `as_of=YYYY-MM-DD`: saldo pada akhir tanggal itu (WIB); tanggal di masa depan ditolak. `meta.as_of` mengulang tanggal yang dipakai.
- Halaman memakai `cursor` dan `limit` (1–500) seperti §5, urut `member_id`, tanpa `updated_since`. Ambil semua halaman untuk mendapat posisi lengkap.

**Mutasi simpanan** (`GET /savings/transactions`)

| Field | Tipe | Keterangan |
|---|---|---|
| `id` | integer | ID mutasi; **pakai ini sebagai kunci** |
| `number` | string\|null | nomor bukti setoran sukarela tunai |
| `member_id`, `member_number`, `usipa_customer_id` | | data anggota |
| `kind` | string | `pokok`, `wajib`, `sukarela` |
| `type` | string | `opening_balance` (saldo awal dari sistem lama), `deposit` (setoran), `reversal` (koreksi) |
| `amount` | integer | rupiah; negatif untuk koreksi |
| `balance_after` | integer | saldo jenis itu sesudah mutasi |
| `reversed_transaction_id` | integer\|null | mutasi yang dikoreksi baris ini |
| `description` | string\|null | |
| `created_at` | ISO 8601 UTC | waktu mutasi |

Mutasi tidak pernah diubah atau dihapus. Koreksi muncul sebagai baris `reversal` baru yang menunjuk mutasi asal.

**Pinjaman** (`GET /loans`)

Hanya pinjaman yang sudah cair: `status` `active` (berjalan) atau `paid_off` (lunas). Pengajuan yang masih menunggu atau ditolak tidak dikirim.

| Field | Tipe | Keterangan |
|---|---|---|
| `id`, `number` | integer, string | ID dan nomor pinjaman RST; `number` dipakai di jadwal angsuran |
| `legacy_number` | string\|null | nomor pinjaman di sistem lama (pinjaman hasil migrasi) |
| `member_id`, `member_number`, `usipa_customer_id` | | data anggota |
| `amount`, `tenor` | integer | pokok (rupiah) dan jumlah angsuran (bulan) |
| `interest_rate_bp` | integer | bunga flat per bulan dari pokok, basis poin (100 = 1%) |
| `admin_fee` | integer | biaya admin saat pencairan |
| `insurance_fee` | integer | biaya asuransi; selalu 0, koperasi tidak memungut asuransi |
| `usipa_payment_type` | string | Jenis Bayar USIPA; selalu `PG` (potong gaji) |
| `total_interest` | integer | bunga seluruh jadwal |
| `principal_paid`, `interest_paid` | integer | yang sudah dibayar |
| `remaining_principal`, `remaining_interest` | integer | sisa |
| `installments_paid` | integer | jumlah angsuran yang sudah dibayar |
| `submitted_at`, `disbursed_at`, `paid_off_at` | ISO 8601 UTC | pengajuan, pencairan, dan pelunasan |
| `updated_at` | ISO 8601 UTC | berubah juga setiap ada pembayaran |

**Jadwal angsuran** (`GET /loans/{number}/installments`): `number`, `period` (YYYY-MM), `principal`, `interest`, `total`, `paid_at`, `payment_id`, `payment_type`, `is_overdue` (belum dibayar dan periodenya sudah lewat atau sudah diposting), dan `deduction_failure` (alasan gagal potong gaji). `meta.overdue_cutoff` = periode pertama yang belum terhitung menunggak.

**Semua angsuran pinjaman** (`GET /loan-installments`): field yang sama ditambah `id` (kunci), `loan_number`, `loan_status`, dan data anggota. **Pakai ini untuk tunggakan:** `overdue=1` mengirim hanya angsuran yang menunggak. Gagal potong gaji dan pergantian bulan tidak mengubah `updated_at` pinjaman, jadi tunggakan baru tidak terlihat lewat sinkron `GET /loans`. Ini posisi saat ini tanpa `updated_since`: ambil semua halaman (`cursor`, `limit` seperti §5), lalu ganti seluruh salinan lama.

**Pembayaran pinjaman** (`GET /loan-payments`): `id` (kunci), `loan_number`, data anggota, `type` (`payroll_deduction` potong gaji, `cash_installment` tunai, `early_payoff` pelunasan dipercepat, `migration` terbayar di sistem lama), `principal`, `interest`, `total`, `installment_numbers`, `description`, `created_at`. Pembayaran tidak pernah diubah.

**Daftar potongan** (`GET /deductions?period=YYYY-MM`)

Daftar potongan gaji simpan pinjam yang dikirim koperasi ke bagian keuangan; angkanya sama dengan berkas daftar potongan.

- Per anggota: data anggota, `wajib_amount`, `installment_amount`, `credit_amount` (angsuran kredit belanja), `total_amount`, rincian `installments[]` (per pinjaman) dan `credit_installments[]` (per kredit belanja), serta `realization`.
- `meta.period_status`: `closed` bila periode sudah diposting (final), `open` bila belum. Periode `open` ditolak 409 `PERIOD_NOT_CLOSED`, kecuali diberi `include_open=1` (angka sementara, bisa berubah).
- Realisasi (`realization`, `outcome`, `failure_reason`, `meta.realization`) hanya diisi untuk periode `closed`. `outcome`: `paid`, `failed` (menjadi tunggakan), atau `skipped` (sudah dibayar dengan cara lain atau kredit dibatalkan).
- `meta.totals` berisi total seluruh periode. Halaman memakai `cursor` dan `limit` seperti §5. Periode tanpa daftar potongan dijawab 404.

**Toko, per bulan** (`/store/monthly`, `/store/member-purchases`, `/store/products-sold`, `/store/purchases`, `/store/stocktakes`)

Angkanya sama dengan laporan toko format PUSKOPAD untuk bulan yang sama. Setiap respons berisi seluruh data bulan itu, tanpa halaman.

- `meta.period_status`: `closed` untuk bulan yang sudah lewat (WIB), `open` untuk bulan berjalan. Bulan berjalan ditolak 409 `PERIOD_NOT_CLOSED`, kecuali diberi `include_open=1`.
- **`closed` di toko tidak berarti terkunci.** Retur sesudah pergantian bulan, pembatalan faktur, atau faktur yang dicatat mundur masih mengubah angka bulan itu. Ambil ulang bulan sebelumnya beberapa kali di awal bulan berikutnya.
- Cara bayar: `cash` tunai, `credit` kredit belanja potong gaji, `wallet` saldo anggota, `transfer` QRIS, `coupon` selalu 0 (belum ada).
- `cost` = HPP (harga beli saat transaksi × qty), `service` = jasa (penjualan − HPP). Hanya transaksi selesai yang dihitung.
- `/store/member-purchases` hanya memuat transaksi milik anggota, jadi jumlahnya bisa lebih kecil dari `/store/monthly`.
- `/store/purchases`: `payment_method` dan `due_date` selalu null karena belum dicatat koperasi. `selling_value` memakai harga jual saat permintaan diterima.
- `/store/stocktakes`: `difference` = stok fisik − stok sistem; `difference_cost` dan `difference_price` = selisih × HPP dan × harga jual.

**Persediaan** (`GET /store/stock`): `id` (kunci), `sku`, `barcodes[]`, `name`, `category`, `unit`, `stock`, `purchase_price` (HPP), `selling_price` (HPJ), `stock_value` (stok × HPP). Posisi saat permintaan diterima; posisi tanggal lampau tidak tersedia. Halaman memakai `cursor` dan `limit` seperti §5, tanpa `updated_since`.

**Transaksi penjualan** (`GET /store/sales`)

| Field | Tipe | Keterangan |
|---|---|---|
| `id`, `number` | integer, string | ID (**kunci**) dan nomor struk |
| `completed_at` | ISO 8601 UTC | waktu transaksi; menentukan bulan laporannya |
| `source` | string | `kasir` atau `online` |
| `status` | string | `completed`, `voided` (dibatalkan), `returned` (diretur) |
| `reversed_at` | ISO 8601 UTC\|null | waktu void atau retur |
| `cashier` | string | nama kasir |
| `member_id`, `member_number`, `usipa_customer_id` | | null untuk transaksi tanpa anggota |
| `subtotal`, `discount`, `total` | integer | rupiah |
| `payments` | objek | `cash`, `credit`, `coupon`, `wallet`, `transfer` |
| `cost`, `service` | integer | HPP dan jasa; `service` 0 bila dibatalkan atau diretur |
| `updated_at` | ISO 8601 UTC | berubah saat void atau retur |

Rincian barang per transaksi tidak dikirim. Void dan retur selalu untuk seluruh transaksi dan muncul sebagai baris yang sama dengan `status` baru.

**Kredit belanja** (`GET /store/credits`)

| Field | Tipe | Keterangan |
|---|---|---|
| `id`, `number` | integer, string | ID (**kunci**) dan nomor kredit RST; `number` dipakai di jadwal angsuran |
| `legacy_number` | string\|null | nomor kredit di sistem PUSKOPAD (kredit hasil impor) |
| `sale_number` | string\|null | nomor struk asal, sama dengan `number` di `GET /store/sales`; null untuk kredit hasil impor |
| `member_id`, `member_number`, `usipa_customer_id` | | data anggota |
| `amount`, `tenor` | integer | pokok (rupiah) dan jumlah angsuran (bulan) |
| `service_rate_bp`, `total_service` | integer | jasa flat per bulan (basis poin) dan jumlah jasa seluruh jadwal |
| `status` | string | `active` (berjalan), `paid_off` (lunas), `cancelled` (penjualannya di-void atau diretur) |
| `principal_paid`, `service_paid` | integer | yang sudah dibayar |
| `remaining_principal`, `remaining_service` | integer | sisa; 0 bila dibatalkan |
| `installments_paid` | integer | jumlah angsuran yang sudah dibayar |
| `created_at`, `paid_off_at`, `cancelled_at` | ISO 8601 UTC | kredit dibuat, lunas, dibatalkan |
| `updated_at` | ISO 8601 UTC | berubah juga setiap ada pembayaran atau pembatalan |

Kredit yang dibatalkan tetap dikirim; hapus dari tagihan di sisi PUSKOPAD. Sisa hutang anggota = jumlah `remaining_principal` + `remaining_service` semua kreditnya.

**Jadwal angsuran kredit** (`GET /store/credits/{number}/installments`): `number`, `period`, `principal`, `service`, `total`, `paid_at`, `payment_id`, `payment_type`, `is_overdue`, `deduction_failure`; artinya sama dengan jadwal angsuran pinjaman. `meta.status` = status kredit; angsuran kredit `cancelled` tidak lagi ditagih.

**Semua angsuran kredit** (`GET /store/credit-installments`): field yang sama ditambah `id` (kunci), `credit_number`, `credit_status`, dan data anggota. Cara pakainya sama dengan `GET /loan-installments`, termasuk `overdue=1` untuk tunggakan. Tanpa `overdue=1`, angsuran kredit yang dibatalkan ikut dikirim.

**Pembayaran kredit** (`GET /store/credit-payments`): `id` (kunci), `credit_number`, data anggota, `type` (`payroll_deduction` potong gaji, `cash_installment` tunai, `migration` terbayar di sistem lama), `principal`, `service`, `total`, `installment_numbers`, `description`, `created_at`. Pembayaran tidak pernah diubah.

**Limit kredit** (`GET /store/credit-limits`): data anggota, `limit`, `limit_source` (`member` khusus anggota, `rank` menurut pangkat, `default` bawaan), `used` (sisa pokok kredit berjalan), `available`. Semua anggota berakun aktif dikirim sekaligus; ganti seluruh salinan setiap kali mengambil.

## 5. Sinkron bertahap

`GET /members`, `GET /savings/transactions`, `GET /loans`, `GET /loan-payments`, `GET /store/sales`, `GET /store/credits`, dan `GET /store/credit-payments` tidak memakai nomor halaman, karena nomor halaman bisa melompati baris yang berubah di tengah sinkron. Gantinya:

| Parameter | Keterangan |
|---|---|
| `updated_since` | hanya baris dengan `updated_at` (anggota, pinjaman, transaksi toko, kredit belanja) atau `created_at` (mutasi, pembayaran) **pada atau sesudah** waktu ini (ISO 8601). Paling aman dalam UTC (`...Z`). Zona seperti `+07:00` harus ditulis `%2B07:00` di URL, karena `+` dibaca sebagai spasi dan ditolak 422 |
| `cursor` | `meta.next_cursor` dari halaman sebelumnya |
| `limit` | 1–500 baris per halaman, bawaan 100 |

Respons:

```json
{
  "data": [ { "id": 12, "member_number": "199001012020011000", "...": "..." } ],
  "meta": { "next_cursor": "WyIyMDI2LTEyLTIy...", "has_more": true, "server_time": "2026-12-22T02:55:00Z" }
}
```

Urutan selalu `updated_at` (mutasi dan pembayaran: `created_at`), lalu `id`. Alurnya:

1. **Sinkron pertama:** panggil endpoint tanpa `updated_since`.
2. Simpan `meta.server_time` dari **halaman pertama** (sebut `T`).
3. Selama `meta.has_more` bernilai `true`, panggil lagi dengan `cursor=<meta.next_cursor>` dan **filter yang sama**.
4. Simpan setiap baris dengan **upsert menurut `id`**. Baris yang sama bisa muncul dua kali (misalnya diubah di tengah sinkron); upsert membuatnya aman.
5. **Sinkron berikutnya:** mulai dari langkah 1 dengan `updated_since=T`.

Baris yang berubah di tengah sinkron pindah ke ujung urutan, sehingga tetap terambil di halaman berikutnya. Anggota tidak pernah dihapus dari RST; anggota yang keluar berubah `membership_status`-nya.

Di semua endpoint ini `meta.server_time` **dimundurkan 5 menit**. Perubahan yang sedang disimpan saat permintaan diterima bisa baru terlihat sesudahnya; dengan jarak ini perubahan itu terambil di sinkron berikutnya. Akibatnya sebagian baris terkirim ulang, dan upsert menurut `id` membuatnya aman.

Kursor yang rusak atau buatan sendiri ditolak dengan 422 `VALIDATION_FAILED`. Bila itu terjadi, ulangi sinkron dari langkah 1 dengan `updated_since` terakhir yang berhasil.

## 6. Contoh

**curl**

```bash
BASE=https://dev.koperasi.example/api/bridging/v1
TOKEN='12|rstdev_...'
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/ping"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/members?limit=200&updated_since=2026-12-21T00:00:00Z"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/members/199001012020011000"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/savings/balances?limit=500&as_of=2026-12-31"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/savings/transactions?limit=500&updated_since=2026-12-21T00:00:00Z"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/loans?limit=500&updated_since=2026-12-21T00:00:00Z"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/deductions?period=2026-11&limit=500"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/loan-installments?overdue=1&limit=500"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/store/monthly?period=2026-11"
```

**PHP (ekstensi curl, tanpa pustaka tambahan)**

```php
<?php
function bridgingGet(string $base, string $token, string $path, array $query = []): array
{
    $ch = curl_init($base.$path.($query ? '?'.http_build_query($query) : ''));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $json = json_decode((string) $body, true);
    if ($status !== 200) {
        throw new RuntimeException("HTTP $status ".($json['code'] ?? '').': '.($json['message'] ?? $body));
    }

    return $json;
}

$base = 'https://dev.koperasi.example/api/bridging/v1';
$token = getenv('KOPERASI_TOKEN');
$since = loadLastSync();            // null pada sinkron pertama
$cursor = null;
$nextSince = null;

do {
    $page = bridgingGet($base, $token, '/members', array_filter([
        'updated_since' => $since,
        'cursor' => $cursor,
        'limit' => 500,
    ]));
    $nextSince ??= $page['meta']['server_time'];   // server_time halaman pertama
    foreach ($page['data'] as $member) {
        upsertMember($member);                       // kunci: $member['id']
    }
    $cursor = $page['meta']['next_cursor'];
} while ($page['meta']['has_more']);

saveLastSync($nextSince);
```

`loadLastSync`, `saveLastSync`, dan `upsertMember` adalah fungsi di sisi PUSKOPAD. Contoh ini hanya menunjukkan alur sinkron. Program lengkap untuk semua data, dengan pengulangan saat 429 dan 503, ada di `docs/contoh/klien-bridging.php` (PHP 7.4 ke atas). Mutasi simpanan, pinjaman, pembayaran pinjaman, transaksi toko, dan kredit belanja disinkronkan dengan pola yang sama: ganti path menjadi `/savings/transactions`, simpan `server_time` terpisah, dan upsert menurut `id` mutasi.

## 7. Error

Semua error berbentuk:

```json
{ "message": "Pesan untuk manusia.", "code": "KODE_STABIL", "errors": { "field": ["..."] } }
```

`errors` hanya ada pada error validasi. Program sebaiknya memeriksa `code`, bukan `message`.

| HTTP | `code` | Arti | Tindakan |
|---|---|---|---|
| 401 | `INTEGRATION_UNAUTHENTICATED` | token tidak ada, salah, dicabut, kedaluwarsa, atau klien dicabut | minta token baru ke koperasi; jangan diulang otomatis |
| 403 | `INTEGRATION_FORBIDDEN_IP` | IP pemanggil tidak terdaftar | kirim IP server ke koperasi |
| 403 | `INTEGRATION_SCOPE_MISSING` | token tidak punya cakupan endpoint itu | minta cakupan tambahan |
| 404 | `NOT_FOUND` | data (mis. NRP, nomor pinjaman, nomor kredit, atau daftar potongan periode itu) tidak ada | |
| 405 | `METHOD_NOT_ALLOWED` | metode selain `GET` | pakai `GET`; API ini baca-saja |
| 409 | `PERIOD_NOT_CLOSED` | periode potong gaji belum diposting, atau bulan laporan toko masih berjalan | ulangi setelah periode selesai, atau kirim `include_open=1` untuk angka sementara |
| 422 | `VALIDATION_FAILED` | parameter salah; rincian di `errors` | perbaiki parameter |
| 429 | `TOO_MANY_REQUESTS` | melewati 60 permintaan per menit, atau terlalu banyak panggilan ditolak dari IP itu | tunggu `Retry-After` detik |
| 503 | `INTEGRATION_DISABLED` | API sedang dimatikan koperasi (pemeliharaan/insiden) | ulangi beberapa menit lagi |
| 500 | `SERVER_ERROR` | kesalahan di server koperasi | laporkan dengan `X-Request-Id` |

## 8. Token: penyerahan, rotasi, dan pencabutan

- Token dibuat oleh admin koperasi dan **hanya terlihat sekali**. Koperasi menyerahkannya lewat saluran aman yang disepakati, bukan chat atau email biasa, dan mencatat penerimanya.
- Simpan token di tempat rahasia (variabel lingkungan atau secret manager), jangan di repositori kode atau log.
- **Rotasi tahunan:** sekitar 14 hari sebelum `token_expires_at`, koperasi membuat token baru. Kedua token berlaku bersamaan sampai PUSKOPAD selesai beralih, lalu token lama dicabut.
- **Bila token bocor:** segera kabari koperasi. Token dicabut saat itu juga dan token baru dibuat.
- Panggilan tercatat di log akses koperasi (waktu, endpoint, parameter, status, IP, `X-Request-Id`), tanpa menyimpan token.

## 9. Kontak dan pelaporan masalah

Laporkan ke admin koperasi dengan menyertakan:
- waktu kejadian;
- endpoint dan parameter;
- status HTTP dan `code`;
- `X-Request-Id` dari respons.
