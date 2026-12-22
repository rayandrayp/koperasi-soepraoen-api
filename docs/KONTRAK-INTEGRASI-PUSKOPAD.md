# Kontrak integrasi API bridging Koperasi RS Tk.II dr. Soepraoen untuk PUSKOPAD

Dokumen ini untuk tim teknis PUSKOPAD yang membangun pemanggil (klien) API bridging. Kontrak versi **0.2.0**.

Rujukan resmi:
- skema lengkap setiap endpoint: `docs/bridging-openapi.json` (OpenAPI 3.1), juga tersedia interaktif di `https://dev.koperasi.example/docs/bridging` (hanya instans dev);
- riwayat perubahan: `docs/CHANGELOG-BRIDGING.md`.

Domain di dokumen ini masih contoh (`koperasi.example`); alamat sebenarnya diberikan koperasi bersama token.

## 1. Ringkasan

- API **baca-saja** (hanya `GET`), JSON UTF-8.
- Uang berupa integer rupiah. Waktu dalam ISO 8601 UTC (`2026-12-22T03:00:00Z`). Tanggal tanpa jam berupa `YYYY-MM-DD`.
- Data saat ini: anggota, master pangkat, dan master satker. Simpanan, pinjaman, potongan, dan toko menyusul setelah kebutuhan PUSKOPAD dikonfirmasi.
- Perubahan yang merusak kontrak hanya lewat `/api/bridging/v2`. Field baru bisa ditambahkan di v1, jadi **abaikan field yang tidak dikenal**.

## 2. Lingkungan

| | Dev / sandbox | Prod |
|---|---|---|
| Base URL | `https://dev.koperasi.example/api/bridging/v1` | `https://koperasi.example/api/bridging/v1` |
| Data | sintetis (50 anggota fiktif), bisa direset kapan saja | data koperasi |
| Token | diawali `<id>|rstdev_` | diawali `<id>|rstprod_` |
| IP pemanggil | semua IP diterima | hanya IP server PUSKOPAD yang didaftarkan |
| `GET /ping` → `environment` | `sandbox` | `production` |

Token dev tidak berlaku di prod, begitu pula sebaliknya. Periksa `environment` dari `GET /ping` saat aplikasi PUSKOPAD mulai berjalan, agar tidak salah lingkungan.

Saat sandbox direset, semua data dev diganti dan token sandbox lama tidak berlaku lagi. Koperasi akan mengirim token baru.

## 3. Autentikasi dan pembatasan

Setiap permintaan wajib membawa header:

```
Authorization: Bearer <token>
Accept: application/json
```

- Kirim token **utuh**, termasuk bagian `<id>|` di depannya.
- Token punya **cakupan**. Saat ini yang dipakai: `members` (anggota dan master). `GET /ping` tidak butuh cakupan.
- Token punya **masa berlaku** (bawaan 365 hari); lihat `token_expires_at` di `GET /ping`.
- Di prod, permintaan hanya diterima dari IP yang didaftarkan koperasi.
- Batas permintaan: **60 per menit per klien**. Bila terlewati, server menjawab 429 dengan header `Retry-After` (detik).
- Header `X-Request-Id` boleh dikirim (8–64 karakter: huruf, angka, `.`, `-`, `_`); server mengembalikannya di respons. Tanpa header itu, server membuat ID sendiri. **Sertakan nilai ini saat melaporkan masalah.**

## 4. Endpoint

| Endpoint | Cakupan | Isi |
|---|---|---|
| `GET /ping` | — | `client`, `environment`, `scopes`, `token_expires_at`, `server_time`, `api_version` |
| `GET /members` | `members` | daftar anggota, sinkron bertahap (§5). Filter `membership_status` |
| `GET /members/{member_number}` | `members` | satu anggota menurut NRP |
| `GET /master/ranks` | `members` | semua pangkat, termasuk yang nonaktif |
| `GET /master/satkers` | `members` | semua satker, termasuk yang nonaktif |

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

## 5. Sinkron bertahap

`GET /members` tidak memakai nomor halaman, karena nomor halaman bisa melompati baris yang berubah di tengah sinkron. Gantinya:

| Parameter | Keterangan |
|---|---|
| `updated_since` | hanya baris dengan `updated_at` **pada atau sesudah** waktu ini (ISO 8601; zona apa pun) |
| `cursor` | `meta.next_cursor` dari halaman sebelumnya |
| `limit` | 1–500 baris per halaman, bawaan 100 |

Respons:

```json
{
  "data": [ { "id": 12, "member_number": "199001012020011000", "...": "..." } ],
  "meta": { "next_cursor": "WyIyMDI2LTEyLTIy...", "has_more": true, "server_time": "2026-12-22T03:00:00Z" }
}
```

Urutan selalu `updated_at`, lalu `id`. Alurnya:

1. **Sinkron pertama:** panggil `GET /members` tanpa `updated_since`.
2. Simpan `meta.server_time` dari **halaman pertama** (sebut `T`).
3. Selama `meta.has_more` bernilai `true`, panggil lagi dengan `cursor=<meta.next_cursor>` dan **filter yang sama**.
4. Simpan setiap baris dengan **upsert menurut `id`**. Baris yang sama bisa muncul dua kali (misalnya diubah di tengah sinkron); upsert membuatnya aman.
5. **Sinkron berikutnya:** mulai dari langkah 1 dengan `updated_since=T`.

Baris yang berubah di tengah sinkron pindah ke ujung urutan, sehingga tetap terambil di halaman berikutnya. Anggota tidak pernah dihapus dari RST; anggota yang keluar berubah `membership_status`-nya.

Kursor yang rusak atau buatan sendiri ditolak dengan 422 `VALIDATION_FAILED`. Bila itu terjadi, ulangi sinkron dari langkah 1 dengan `updated_since` terakhir yang berhasil.

## 6. Contoh

**curl**

```bash
BASE=https://dev.koperasi.example/api/bridging/v1
TOKEN='12|rstdev_...'
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/ping"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/members?limit=200&updated_since=2026-12-21T00:00:00Z"
curl -sS -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE/members/199001012020011000"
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

`loadLastSync`, `saveLastSync`, dan `upsertMember` adalah fungsi di sisi PUSKOPAD.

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
| 404 | `NOT_FOUND` | data (mis. NRP) tidak ada | |
| 422 | `VALIDATION_FAILED` | parameter salah; rincian di `errors` | perbaiki parameter |
| 429 | `TOO_MANY_REQUESTS` | melewati 60 permintaan per menit | tunggu `Retry-After` detik |
| 503 | `INTEGRATION_DISABLED` | API sedang dimatikan koperasi (pemeliharaan/insiden) | ulangi beberapa menit lagi |
| 500 | `SERVER_ERROR` | kesalahan di server koperasi | laporkan dengan `X-Request-Id` |

## 8. Token: penyerahan, rotasi, dan pencabutan

- Token dibuat oleh admin koperasi dan **hanya terlihat sekali**. Koperasi menyerahkannya lewat saluran aman yang disepakati, bukan chat atau email biasa, dan mencatat penerimanya.
- Simpan token di tempat rahasia (variabel lingkungan atau secret manager), jangan di repositori kode atau log.
- **Rotasi tahunan:** sekitar 14 hari sebelum `token_expires_at`, koperasi membuat token baru. Kedua token berlaku bersamaan sampai PUSKOPAD selesai beralih, lalu token lama dicabut.
- **Bila token bocor:** segera kabari koperasi. Token dicabut saat itu juga dan token baru dibuat.
- Setiap panggilan tercatat di log akses koperasi (waktu, endpoint, parameter, status, IP, `X-Request-Id`), tanpa menyimpan token.

## 9. Kontak dan pelaporan masalah

Laporkan ke admin koperasi dengan menyertakan:
- waktu kejadian;
- endpoint dan parameter;
- status HTTP dan `code`;
- `X-Request-Id` dari respons.
