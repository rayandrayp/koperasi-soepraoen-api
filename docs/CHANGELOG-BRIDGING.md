# Changelog API bridging

Perubahan kontrak API bridging PUSKOPAD (`/api/bridging/v1`, `docs/bridging-openapi.json`), terbaru di atas. Perubahan yang merusak kontrak hanya lewat `/api/bridging/v2`. Penambahan field boleh terjadi di v1, dan pemanggil harus mengabaikan field yang tidak dikenal. Rancangan lengkap ada di `docs/RENCANA-BRIDGING.md`.

## 0.1.0 — 2026-12-22 (fondasi, B1)

**Autentikasi dan pengamanan** (berlaku di semua endpoint)
- Header `Authorization: Bearer <token>`. Token milik klien integrasi dan berbentuk `<id>|<prefix>…`, dengan prefix lingkungan `rstdev_` di dev atau `rstprod_` di prod. Kirim token utuh, termasuk `<id>|`.
- IP pemanggil harus terdaftar di klien (IP atau CIDR).
- Batas permintaan per klien: `BRIDGING_RATE_PER_MINUTE` per menit (bawaan 60).
- Error:
  - 401 `INTEGRATION_UNAUTHENTICATED`: token tidak ada, tidak dikenal, dicabut, atau kedaluwarsa, atau kliennya dicabut.
  - 403 `INTEGRATION_FORBIDDEN_IP`: IP tidak terdaftar.
  - 403 `INTEGRATION_SCOPE_MISSING`: token tidak punya cakupan endpoint.
  - 429 `TOO_MANY_REQUESTS`.
  - 503 `INTEGRATION_DISABLED`: API dimatikan koperasi.
- Setiap respons membawa header `X-Request-Id`. Sertakan saat melaporkan masalah.
- Setiap panggilan dicatat di log akses koperasi.

**Endpoint**
- `GET /ping`: `client`, `environment` (`sandbox`/`production`), `scopes`, `token_expires_at`, `server_time`, `api_version`. Tidak butuh cakupan.
