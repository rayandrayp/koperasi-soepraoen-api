# Changelog API

Semua perubahan kontrak API (`openapi.json`) dicatat di sini, terbaru di atas.

## 0.3.0 — 2026-12-11 (Milestone 3)

Ditambahkan:
- Shift kasir:
  - `POST /shifts` (201) — `{ opening_cash }`. Error `SHIFT_ALREADY_OPEN` (409).
  - `GET /shifts/current` — shift terbuka milik pengguna dengan `summary`, atau `{ data: null }`.
  - `GET /shifts` (filter `user_id` khusus admin, `status`, `from`, `to`), `GET /shifts/{id}`.
  - `POST /shifts/{id}/close` — `{ counted_cash, note? }`. Error `SHIFT_CLOSED` (409).
- Keranjang tertahan: `GET /held-carts`, `POST /held-carts` (201), `PUT /held-carts/{id}`, `DELETE /held-carts/{id}` (204) — `{ label?, items: [{ product_id, quantity }], discount?: { type, value } }`.
- Penjualan:
  - `POST /sales/preview` — `{ items, discount? }` → subtotal, diskon, total, `max_discount_without_authorization`, `requires_authorization`.
  - `POST /sales` (201; 200 bila pengulangan) — header `Idempotency-Key`; `{ items, discount?, payments: [{ method: "cash", amount, cash_received }], supervisor?: { username, password } }`.
  - `GET /sales` (filter `q`, `status`, `cashier_id`, `cash_shift_id`, `from`, `to`), `GET /sales/{id}`, `GET /sales/{id}/receipt`.
  - `POST /sales/{id}/void`, `POST /sales/{id}/return` — header `Idempotency-Key`; `{ reason, supervisor? }`.
- Tipe mutasi stok: `sale_out`, `sale_return_in` (referensi `sale` dan `sale_reversal`).
- Kode error baru: `IDEMPOTENCY_KEY_REUSED` (422), `SHIFT_CLOSED` (409), `SALE_ALREADY_REVERSED` (409), `VOID_NOT_ALLOWED` (409), `RETURN_PERIOD_EXPIRED` (422). Mulai dipakai: `SHIFT_NOT_OPEN` (409), `SHIFT_ALREADY_OPEN` (409), `PAYMENT_TOTAL_MISMATCH` (422), `SUPERVISOR_AUTH_FAILED` (403).
- Header respons `Idempotent-Replayed: true|false` pada pembuatan penjualan, void, dan retur.

## 0.2.0 — 2026-12-10 (Milestone 2)

Diubah:
- `Product` kini memuat `stock_available` (sementara = `stock_on_hand`; reservasi online mulai M6) dan `is_low_stock`.
- `GET /products` menerima filter `low_stock`.

Ditambahkan:
- Supplier: `GET /suppliers` (filter `q`, `is_active`), `POST /suppliers` (201), `PATCH /suppliers/{id}`. Tidak ada hapus.
- Pembelian:
  - `GET /purchases` (filter `q`, `supplier_id`, `from`, `to`, `status`), `GET /purchases/{id}`.
  - `POST /purchases` (201) — `{ supplier_id, invoice_number?, purchased_on, notes?, items: [{ product_id, quantity, unit_cost }] }`; total dihitung server.
  - `POST /purchases/{id}/void` — `{ reason }`.
- Stok:
  - `GET /products/{id}/stock-movements` (kartu stok; filter `type`, `from`, `to`).
  - `POST /products/{id}/stock-adjustments` (201) — `{ quantity, reason, note }`.
- Opname:
  - `GET /stocktakes` (filter `status`), `POST /stocktakes` (201), `GET /stocktakes/{id}`.
  - `GET /stocktakes/{id}/items` (filter `has_difference`), `PUT /stocktakes/{id}/items` — `{ items: [{ product_id, counted_quantity|null }] }`.
  - `POST /stocktakes/{id}/confirm`, `POST /stocktakes/{id}/cancel`.
- Tipe mutasi stok: `purchase_in`, `purchase_void`, `adjustment`, `stocktake`.
- Kode error: `PURCHASE_ALREADY_VOIDED` (409), `STOCKTAKE_CLOSED` (409), `STOCKTAKE_EMPTY` (422).

## 0.1.0 — 2026-12-10 (Milestone 1)

Diubah:
- `User` (`/me`, login) kini memuat `must_change_password` dan `member` (`member_number`, `work_unit`, `status`) untuk akun anggota.
- Akun dengan `must_change_password: true` mendapat 403 `PASSWORD_CHANGE_REQUIRED` di semua endpoint kecuali `/me`, `/auth/logout`, dan `/auth/change-password`.
- Login akun tanpa password (anggota hasil impor) memberi 401 `INVALID_CREDENTIALS`.

Ditambahkan:
- `POST /auth/change-password` — `{ current_password, password, password_confirmation }` → `{ data: User }`.
- Master data `work-units`, `categories`, `units`: `GET` (filter `q`, `is_active`, paginasi), `POST`, `PATCH /{id}`. Tidak ada hapus.
- Anggota: `GET /members` (filter `q`, `status`, `work_unit_id`, `sort`), `POST /members` (201, password sementara di `meta.temporary_password`), `GET`/`PATCH /members/{id}`, `POST /members/{id}/activate`, `/deactivate`, `/reset-password`.
- Produk: `GET /products` (filter `q`, `category_id`, `is_active`, `is_online`, `is_favorite`, `sort`), `GET /products/lookup?barcode=`, `POST /products`, `GET`/`PATCH /products/{id}`, `POST /products/{id}/barcodes`, `DELETE /products/{id}/barcodes/{barcode}`, `POST`/`DELETE /products/{id}/photo` (multipart).
- Impor: `POST /imports/products`, `POST /imports/members` (multipart `file`), `GET /imports`, `GET /imports/{id}`, `GET /imports/{id}/rows`, `GET /imports/{id}/invalid-rows.csv`, `POST /imports/{id}/commit`, `POST /imports/{id}/cancel`.
- Paginasi daftar: `page`, `per_page` (default 25, maks 100), `sort` (awalan `-` untuk menurun); respons `{ data, links, meta }`.
- Kode error: `PASSWORD_CHANGE_REQUIRED` (403), `IMPORT_STALE` (409), `IMPORT_CANCELLED` (409), `IMPORT_EMPTY` (422). Mulai dipakai: `IMPORT_ALREADY_COMMITTED` (409), `STOCK_INSUFFICIENT` (409).

## 0.0.1 — 2026-12-10 (Milestone 0)

Ditambahkan:
- Prefix `/api/v1`, autentikasi cookie sesi Sanctum (SPA) dengan `GET /sanctum/csrf-cookie`.
- `POST /api/v1/auth/login` — `{ username, password }` → `{ data: User }`. Error: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403), `VALIDATION_FAILED` (422), `TOO_MANY_REQUESTS` (429).
- `POST /api/v1/auth/logout` → 204.
- `GET /api/v1/me` → `{ data: User }` dengan `roles` (`admin`/`kasir`/`anggota`).
- `GET /api/v1/health` → `{ status, database, time }`; 503 `SERVICE_UNAVAILABLE` bila database tidak terhubung.
- Skema error seragam `ApiError` `{ message, code, errors? }` dan daftar kode stabil.
- Waktu dikirim dalam ISO 8601 UTC.
