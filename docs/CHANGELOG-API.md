# Changelog API

Semua perubahan kontrak API (`openapi.json`) dicatat di sini, terbaru di atas.

## 0.0.1 — 2026-12-10 (Milestone 0)

Ditambahkan:
- Prefix `/api/v1`, autentikasi cookie sesi Sanctum (SPA) dengan `GET /sanctum/csrf-cookie`.
- `POST /api/v1/auth/login` — `{ username, password }` → `{ data: User }`. Error: `INVALID_CREDENTIALS` (401), `ACCOUNT_INACTIVE` (403), `VALIDATION_FAILED` (422), `TOO_MANY_REQUESTS` (429).
- `POST /api/v1/auth/logout` → 204.
- `GET /api/v1/me` → `{ data: User }` dengan `roles` (`admin`/`kasir`/`anggota`).
- `GET /api/v1/health` → `{ status, database, time }`; 503 `SERVICE_UNAVAILABLE` bila database tidak terhubung.
- Skema error seragam `ApiError` `{ message, code, errors? }` dan daftar kode stabil.
- Waktu dikirim dalam ISO 8601 UTC.
