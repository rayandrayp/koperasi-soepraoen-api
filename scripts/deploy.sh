#!/usr/bin/env bash
# Deploy API ke salah satu instans di server (docs/DEPLOYMENT.md §12).
#
#   scripts/deploy.sh dev [cabang]   # bawaan: main
#   scripts/deploy.sh prod vX.Y.Z    # prod hanya dari tag rilis
#
# Rollback prod: jalankan lagi dengan tag sebelumnya. Migrasi dibuat aditif, jadi kode lama tetap berjalan
# di skema baru. Bila langkah gagal setelah `artisan down`, instans dibiarkan dalam mode pemeliharaan agar
# tidak melayani kode/skema setengah jadi; perbaiki lalu jalankan ulang, atau `php artisan up` secara manual.
#
# Lokasi dan nama dapat diubah lewat variabel lingkungan:
#   DEPLOY_DIR_DEV / DEPLOY_DIR_PROD     direktori API   (bawaan /var/www/koperasi-api-dev, /var/www/koperasi-api)
#   DEPLOY_URL_DEV / DEPLOY_URL_PROD     URL dasar        (bawaan https://dev.koperasi.example, https://koperasi.example)
#   DEPLOY_QUEUE_DEV / DEPLOY_QUEUE_PROD program supervisor (bawaan koperasi-dev-queue, koperasi-queue)
#   DEPLOY_PHP                           perintah PHP     (bawaan php8.3; `php` di server bersama bisa versi lain)
set -euo pipefail

usage() {
    echo "Pemakaian: $0 dev [cabang] | $0 prod vX.Y.Z" >&2
    exit 2
}

target="${1:-}"
case "$target" in
    dev)
        ref="${2:-main}"
        dir="${DEPLOY_DIR_DEV:-/var/www/koperasi-api-dev}"
        url="${DEPLOY_URL_DEV:-https://dev.koperasi.example}"
        queue="${DEPLOY_QUEUE_DEV:-koperasi-dev-queue}"
        expected_env="sandbox"
        ;;
    prod)
        ref="${2:-}"
        [[ "$ref" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Prod hanya dari tag rilis vX.Y.Z." >&2; usage; }
        dir="${DEPLOY_DIR_PROD:-/var/www/koperasi-api}"
        url="${DEPLOY_URL_PROD:-https://koperasi.example}"
        queue="${DEPLOY_QUEUE_PROD:-koperasi-queue}"
        expected_env="production"
        ;;
    *)
        usage
        ;;
esac

php="${DEPLOY_PHP:-php8.3}"
composer="$(command -v composer)"

cd "$dir"

# Pastikan direktori ini memang instans yang dimaksud, agar prod tidak ter-deploy dengan .env dev atau sebaliknya.
actual_env="$(grep -E '^BRIDGING_ENVIRONMENT=' .env | tail -n1 | cut -d= -f2- | tr -d '"'\''' || true)"
if [[ "$actual_env" != "$expected_env" ]]; then
    echo "BRIDGING_ENVIRONMENT di $dir/.env adalah '${actual_env:-kosong}', seharusnya '$expected_env'. Deploy dibatalkan." >&2
    exit 1
fi

git fetch --tags --prune origin
if [[ "$target" == "prod" ]]; then
    git rev-parse -q --verify "refs/tags/$ref" >/dev/null || { echo "Tag $ref tidak ditemukan." >&2; exit 1; }
fi

echo "==> $target: $(git describe --tags --always) -> $ref"
"$php" artisan down --retry=30

if [[ "$target" == "prod" ]]; then
    git checkout --quiet --detach "refs/tags/$ref"
else
    git checkout --quiet "$ref"
    git merge --ff-only --quiet "origin/$ref"
fi

"$php" "$composer" install --no-dev --optimize-autoloader --no-interaction
"$php" artisan migrate --force
"$php" artisan optimize
"$php" artisan up

sudo supervisorctl restart "$queue:*"

health="$(curl -fsS --max-time 15 "$url/api/v1/health")"
echo "$health"
grep -q '"status":"ok"' <<<"$health" || { echo "Health check tidak ok." >&2; exit 1; }
echo "==> Selesai: $target di $(git describe --tags --always)"
