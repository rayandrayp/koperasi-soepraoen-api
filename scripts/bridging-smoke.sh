#!/usr/bin/env bash
# Smoke test API bridging: memanggil setiap endpoint dan memeriksa status 200 serta bentuk JSON.
#
#   scripts/bridging-smoke.sh https://dev.koperasi.example/api/bridging/v1 <token>
#
# Butuh curl dan php (pemeriksaan JSON memakai php -r karena jq belum tentu terpasang).
# Token butuh cakupan members, savings, loans, deductions, dan store. Keluar dengan kode 1 pada kegagalan pertama.
set -euo pipefail

if [ $# -ne 2 ]; then
  echo "Pemakaian: $0 <base-url> <token>" >&2
  exit 2
fi

BASE="${1%/}"
TOKEN="$2"
BODY="$(mktemp)"
trap 'rm -f "$BODY"' EXIT

# call <path> <kunci wajib dipisah koma; titik = bertingkat, [] = elemen pertama daftar>
call() {
  local path="$1" keys="$2" status
  status="$(curl -sS -o "$BODY" -w '%{http_code}' -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' "$BASE$path")"
  if [ "$status" != "200" ]; then
    echo "GAGAL  GET $path -> HTTP $status"
    head -c 500 "$BODY"; echo
    exit 1
  fi
  php -r '
    $doc = json_decode(file_get_contents($argv[1]), true);
    if (! is_array($doc)) { fwrite(STDERR, "bukan JSON\n"); exit(1); }
    foreach (explode(",", $argv[2]) as $key) {
      $node = $doc;
      foreach (explode(".", $key) as $part) {
        if ($part === "[]") {
          if (! is_array($node) || ! array_is_list($node) || $node === []) { fwrite(STDERR, "$key: daftar kosong\n"); exit(1); }
          $node = $node[0];
          continue;
        }
        if (! is_array($node) || ! array_key_exists($part, $node)) { fwrite(STDERR, "kunci $key tidak ada\n"); exit(1); }
        $node = $node[$part];
      }
    }
  ' "$BODY" "$keys" || { echo "GAGAL  GET $path -> bentuk JSON tidak sesuai"; exit 1; }
  echo "OK     GET $path"
}

# json <ekspresi PHP atas $d> : membaca nilai dari respons terakhir
json() {
  php -r '$d = json_decode(file_get_contents($argv[1]), true); echo '"$1"';' "$BODY"
}

call /ping data.client,data.environment,data.scopes,data.server_time,data.api_version
echo "       lingkungan: $(json '$d["data"]["environment"]'), versi kontrak: $(json '$d["data"]["api_version"]')"

call '/members?limit=2' 'data.[].id,data.[].member_number,data.[].membership_status,data.[].updated_at,meta.has_more,meta.next_cursor,meta.server_time'
NRP="$(json '$d["data"][0]["member_number"]')"
CURSOR="$(json '$d["meta"]["next_cursor"] ?? ""')"
if [ -n "$CURSOR" ]; then
  call "/members?limit=2&cursor=$CURSOR" 'data.[].id,meta.has_more'
fi

call "/members/$NRP" data.id,data.member_number
call /master/ranks 'data.[].id,data.[].name'
call /master/satkers 'data.[].id,data.[].name'

call '/savings/balances?limit=2' 'data.[].member_id,data.[].member_number,data.[].pokok,data.[].wajib,data.[].sukarela,data.[].total,meta.has_more,meta.next_cursor'
CURSOR="$(json '$d["meta"]["next_cursor"] ?? ""')"
if [ -n "$CURSOR" ]; then
  call "/savings/balances?limit=2&cursor=$CURSOR" 'data.[].member_id,meta.has_more'
fi
call "/savings/balances?limit=2&as_of=$(date -u -d '7 days ago' +%F 2>/dev/null || date -u -v-7d +%F)" 'data.[].total,meta.as_of'
call '/savings/transactions?limit=5' 'data.[].id,data.[].member_number,data.[].kind,data.[].type,data.[].amount,data.[].created_at,meta.server_time'

call '/loans?limit=2' 'data.[].number,data.[].member_number,data.[].status,data.[].remaining_principal,meta.has_more,meta.server_time'
LOAN="$(json '$d["data"][0]["number"]')"
call "/loans/$LOAN/installments" 'data.[].number,data.[].period,data.[].is_overdue,meta.loan_number'
call '/loan-installments?overdue=1&limit=5' 'data.[].id,data.[].loan_number,data.[].member_number,data.[].is_overdue,meta.overdue_cutoff'
call '/loan-payments?limit=5' 'data.[].loan_number,data.[].type,data.[].total,meta.server_time'
PERIOD="$(date -u -d "$(date -u +%Y-%m-15) -1 month" +%Y-%m 2>/dev/null || date -u -v-1m +%Y-%m)"
call "/deductions?period=$PERIOD" 'data.[].member_number,data.[].total_amount,data.[].realization,meta.period_status,meta.totals.total'

call "/store/monthly?period=$PERIOD" 'data.period,data.sales.total,data.cost,data.service,meta.period_status'
call "/store/member-purchases?period=$PERIOD" 'data.[].member_number,data.[].total,data.[].service'
call "/store/products-sold?period=$PERIOD" 'data.[].sku,data.[].quantity,data.[].revenue'
call "/store/purchases?period=$PERIOD" 'data.[].number,data.[].supplier,data.[].total'
call "/store/stocktakes?period=$PERIOD" 'data.[].stocktake_number,data.[].difference'
call '/store/stock?limit=5' 'data.[].sku,data.[].stock,data.[].stock_value,meta.has_more'
call '/store/sales?limit=5' 'data.[].number,data.[].status,data.[].total,data.[].payments.cash,data.[].updated_at,meta.server_time'

call '/store/credits?limit=5' 'data.[].number,data.[].member_number,data.[].status,data.[].remaining_principal,meta.server_time'
CREDIT="$(json '$d["data"][0]["number"]')"
call "/store/credits/$CREDIT/installments" 'data.[].number,data.[].period,data.[].is_overdue,meta.credit_number'
call '/store/credit-installments?limit=5' 'data.[].id,data.[].credit_number,data.[].credit_status,data.[].is_overdue,meta.overdue_cutoff'
call '/store/credit-payments?limit=5' 'data.[].credit_number,data.[].type,data.[].total,meta.server_time'
call /store/credit-limits 'data.[].member_number,data.[].limit,data.[].used,data.[].available'

echo "Semua endpoint OK."
