// Skenario uji beban (docs/UJI-BEBAN.md). Dijalankan oleh uji.ps1; pilih skenario dengan -e SKENARIO=.
import http from 'k6/http';
import exec from 'k6/execution';
import { sleep } from 'k6';
import { SharedArray } from 'k6/data';
import { Counter, Rate, Trend } from 'k6/metrics';

const BASE = 'http://127.0.0.1:8140';
const API = `${BASE}/api/v1`;
const SKENARIO = __ENV.SKENARIO;
const VUS = Number(__ENV.VUS || 5);
const RAMP = Number(__ENV.RAMP || 30);
const HOLD = Number(__ENV.HOLD || 60);
const PASSWORD = 'beban12345';
const PIN = '246810';
const TOTAL_ANGGOTA = 1200;

const sesi = new SharedArray('sesi', () => {
    try {
        return JSON.parse(open(__ENV.SESI));
    } catch (e) {
        return [];
    }
});

const BACA = ['me', 'wallet', 'katalog', 'katalog_cari', 'kategori', 'pesanan_daftar', 'simpanan', 'pinjaman', 'kode_bayar_status', 'pesanan_status', 'pesanan_qris_status', 'kasir_shift', 'kasir_lookup', 'kasir_preview', 'rekonsiliasi', 'csrf'];
const TRANSAKSI = ['kasir_jual', 'kasir_buka_shift', 'kode_bayar_terbit', 'checkout'];
const KELAS = ['2xx', '4xx', '429', '5xx', 'putus'];
const KODE = ['STOCK_INSUFFICIENT', 'WALLET_INSUFFICIENT', 'TOO_MANY_REQUESTS', 'SERVER_ERROR', 'LAINNYA', 'ULANGAN', 'BARU'];

const dur = new Trend('dur', true);
const hasil = new Counter('hasil');
const kode = new Counter('kode');
const gagal = new Rate('gagal');

// Submetrik per tag hanya muncul di ringkasan k6 bila punya threshold.
const thresholds = { gagal: [{ threshold: 'rate<0.05', abortOnFail: ['A', 'C'].includes(SKENARIO), delayAbortEval: `${RAMP + 15}s` }] };
for (const j of ['baca', 'transaksi', 'login']) thresholds[`dur{jenis:${j}}`] = ['max>=0'];
for (const ep of [...BACA, ...TRANSAKSI, 'login']) {
    thresholds[`dur{ep:${ep}}`] = ['max>=0'];
    for (const k of KELAS) thresholds[`hasil{ep:${ep},kelas:${k}}`] = ['count>=0'];
}
for (const k of KODE) for (const ep of ['checkout', 'kasir_jual']) thresholds[`kode{ep:${ep},kode:${k}}`] = ['count>=0'];

const bertahap = (fungsi) => ({ executor: 'ramping-vus', startVUs: 0, stages: [{ duration: `${RAMP}s`, target: VUS }, { duration: `${HOLD}s`, target: VUS }], gracefulRampDown: '0s', gracefulStop: '30s', exec: fungsi });
const sekali = (fungsi, vus) => ({ executor: 'per-vu-iterations', vus, iterations: 1, maxDuration: '3m', exec: fungsi });

const SKENARIO_K6 = {
    A: { anggota: bertahap('pemakaianWajar'), kasir: { executor: 'constant-vus', vus: 2, duration: `${RAMP + HOLD}s`, exec: 'kasir' } },
    B: { login: { executor: 'constant-arrival-rate', rate: 1000, timeUnit: '60s', duration: '60s', preAllocatedVUs: 200, maxVUs: 1000, exec: 'lonjakanLogin' } },
    SESI: { login: { executor: 'shared-iterations', vus: 6, iterations: TOTAL_ANGGOTA + 3, maxDuration: '10m', exec: 'lengkapiSesi' } },
    C: { anggota: bertahap('polling') },
    G: { anggota: sekali('terbitSerentak', 300) },
    D: { anggota: sekali('rebutanStok', 300), kasir: sekali('kasirRebutan', 2) },
    E: { anggota: sekali('rebutanSaldo', 20) },
    F: { anggota: sekali('ulangCheckout', 50), kasir: sekali('ulangPenjualan', 2) },
    REKON: { admin: sekali('rekonsiliasi', 1) },
};

export const options = {
    scenarios: SKENARIO_K6[SKENARIO],
    thresholds,
    noCookiesReset: SKENARIO !== 'B' && SKENARIO !== 'SESI',
    batchPerHost: 20,
    summaryTrendStats: ['count', 'avg', 'med', 'p(95)', 'p(99)', 'max'],
    setupTimeout: '60s',
};

const nrp = (i) => String(31000001 + i);
const username = (i) => (i < TOTAL_ANGGOTA ? nrp(i) : ['kasir.beban1', 'kasir.beban2', 'admin'][i - TOTAL_ANGGOTA]);
const uuid = () => 'xxxxxxxxxxxxxxxx'.replace(/x/g, () => Math.floor(Math.random() * 16).toString(16)) + Date.now().toString(16);
const acak = (daftar) => daftar[Math.floor(Math.random() * daftar.length)];

function terukur() {
    return !['A', 'C'].includes(SKENARIO) || Date.now() - exec.scenario.startTime >= RAMP * 1000;
}

function catat(res, ep) {
    const s = res.status;
    const kelas = s === 0 ? 'putus' : s === 429 ? '429' : s >= 500 ? '5xx' : s >= 400 ? '4xx' : '2xx';
    if (terukur()) {
        const jenis = ep === 'login' ? 'login' : TRANSAKSI.includes(ep) ? 'transaksi' : 'baca';
        dur.add(res.timings.duration, { ep, jenis });
        hasil.add(1, { ep, kelas });
        gagal.add(kelas === '5xx' || kelas === 'putus');
    }
    if (ep === 'checkout' || ep === 'kasir_jual') {
        let k = s === 200 ? 'ULANGAN' : s === 201 ? 'BARU' : 'LAINNYA';
        if (s >= 400) {
            const c = isi(res).code;
            k = KODE.includes(c) ? c : 'LAINNYA';
        }
        kode.add(1, { ep, kode: k });
    }
    if (s === 0 || s >= 400) {
        const c = s === 0 ? res.error : `${isi(res).code || ''} ${isi(res).message || String(res.body).slice(0, 120)}`;
        if (s === 0 || s >= 500 || !['STOCK_INSUFFICIENT', 'WALLET_INSUFFICIENT'].includes(isi(res).code)) console.log(`GAGAL|${ep}|${s}|${c}`);
    }
    return res;
}

function isi(res) {
    try {
        return res.json() || {};
    } catch (e) {
        return {};
    }
}

function header(tulis, kunci) {
    const h = { Accept: 'application/json', Origin: BASE, Referer: `${BASE}/` };
    if (tulis) {
        const x = http.cookieJar().cookiesForURL(BASE)['XSRF-TOKEN'];
        h['Content-Type'] = 'application/json';
        h['X-XSRF-TOKEN'] = x ? decodeURIComponent(x[0]) : '';
    }
    if (kunci) h['Idempotency-Key'] = kunci;
    return h;
}

const param = (ep, tulis, kunci) => ({ headers: header(tulis, kunci), tags: { name: ep }, timeout: '30s' });
const ambil = (path, ep) => catat(http.get(API + path, param(ep, false)), ep);
const kirim = (path, body, ep, kunci) => catat(http.post(API + path, JSON.stringify(body), param(ep, true, kunci)), ep);

let pemilik = null;
function pakaiSesi(i) {
    if (pemilik === i) return;
    const s = sesi.find((x) => x.u === username(i));
    if (!s) exec.test.abort(`Sesi ${username(i)} tidak ada.`);
    const jar = http.cookieJar();
    jar.set(BASE, 'koperasi_session', s.s);
    jar.set(BASE, 'XSRF-TOKEN', s.x);
    pemilik = i;
}

function masuk(i) {
    catat(http.get(`${BASE}/sanctum/csrf-cookie`, param('csrf', false)), 'csrf');
    const res = kirim('/auth/login', { username: username(i), password: PASSWORD }, 'login');
    if (res.status === 200) console.log(`SESI|${JSON.stringify({ u: username(i), s: res.cookies.koperasi_session[0].value, x: res.cookies['XSRF-TOKEN'][0].value })}`);
}

export function lonjakanLogin() {
    masuk(exec.scenario.iterationInTest);
}

export function lengkapiSesi() {
    const i = exec.scenario.iterationInTest;
    if (!sesi.some((x) => x.u === username(i))) {
        http.cookieJar().clear(BASE);
        masuk(i);
    }
}

export function setup() {
    if (!['D', 'E', 'F', 'G'].includes(SKENARIO)) return {};
    pakaiSesi(500);
    const cari = (q) => isi(http.get(`${API}/catalog/products?q=${encodeURIComponent(q)}`, param('persiapan', false))).data[0].id;
    return { rebutan: cari('Produk Rebutan'), saldo: cari('Produk Uji Saldo'), biasa: cari('Beras Uji 1'), mulai: Date.now() + 10000 };
}

// ---- A ----
const AKSI = [
    ['/me', 'me'], ['/me/wallet', 'wallet'], ['/catalog/categories', 'kategori'], ['/me/orders', 'pesanan_daftar'],
    ['/me/savings', 'simpanan'], ['/me/loans', 'pinjaman'],
];
export function pemakaianWajar() {
    pakaiSesi(exec.vu.idInTest % TOTAL_ANGGOTA);
    const r = Math.random();
    if (r < 0.25) ambil(`/catalog/products?page=${1 + Math.floor(Math.random() * 20)}`, 'katalog');
    else if (r < 0.4) ambil(`/catalog/products?q=${encodeURIComponent(acak(['Beras', 'Kopi', 'Sabun', 'Susu', 'Uji 12']))}`, 'katalog_cari');
    else ambil(...acak(AKSI));
    sleep(3 + Math.random() * 7);
}

// Iterasi pertama kedua kasir bernomor 0 dan 1, sehingga masing-masing memakai akun berbeda.
let nomorKasir = null;
let shiftTerbuka = false;
function siapkanKasir() {
    if (nomorKasir === null) nomorKasir = exec.scenario.iterationInTest % 2;
    pakaiSesi(TOTAL_ANGGOTA + nomorKasir);
    if (shiftTerbuka) return;
    if (!isi(ambil('/shifts/current', 'kasir_shift')).data) kirim('/shifts', { opening_cash: 200000 }, 'kasir_buka_shift');
    shiftTerbuka = true;
}

const tunai = (total) => [{ method: 'cash', amount: total, cash_received: total }];

export function kasir() {
    siapkanKasir();
    const items = {};
    let total = 0;
    for (let n = 0; n < 3; n++) {
        const p = isi(ambil(`/products/lookup?barcode=899${String(1 + Math.floor(Math.random() * 500)).padStart(10, '0')}`, 'kasir_lookup')).data;
        if (p && !items[p.id]) {
            items[p.id] = { product_id: p.id, quantity: 1 };
            total += p.selling_price;
        }
        sleep(1);
    }
    const keranjang = Object.values(items);
    if (keranjang.length) {
        kirim('/sales/preview', { items: keranjang }, 'kasir_preview');
        sleep(1);
        kirim('/sales', { items: keranjang, payments: tunai(total) }, 'kasir_jual', uuid());
    }
    sleep(2);
}

// ---- C ----
let pantau = null;
export function polling() {
    const i = exec.vu.idInTest % TOTAL_ANGGOTA;
    pakaiSesi(i);
    const awal = Date.now();
    if (i % 2 === 0) {
        if (pantau === null) {
            const d = isi(kirim('/me/pay-tokens', { pin: PIN }, 'kode_bayar_terbit')).data;
            pantau = d ? d.id : null;
        } else {
            const d = isi(ambil(`/me/pay-tokens/${pantau}`, 'kode_bayar_status')).data;
            if (d && d.status !== 'active') pantau = null;
        }
    } else if (pantau === null) {
        if (i % 10 === 1) {
            const p = isi(ambil('/catalog/products?q=Kopi', 'katalog_cari')).data;
            const d = p && isi(kirim('/me/orders', { items: [{ product_id: acak(p).id, quantity: 1 }], payment_method: 'qris' }, 'checkout', uuid())).data;
            pantau = d ? { id: d.id, ep: 'pesanan_qris_status' } : null;
        } else {
            const d = isi(ambil('/me/orders', 'pesanan_daftar')).data;
            pantau = d && d.length ? { id: d[0].id, ep: 'pesanan_status' } : null;
        }
    } else {
        ambil(`/me/orders/${pantau.id}`, pantau.ep);
    }
    sleep(Math.max(0, 2 - (Date.now() - awal) / 1000));
}

// ---- D, E, F, G ----
const tunggu = (mulai) => sleep(Math.max(0, (mulai - Date.now()) / 1000));
const bodyPesanan = (id, saldo) => (saldo ? { items: [{ product_id: id, quantity: 1 }], payment_method: 'wallet', pin: PIN } : { items: [{ product_id: id, quantity: 1 }], payment_method: 'pay_at_store' });
const serentak = (path, badan, kunci, ep) => http.batch(kunci.map((k) => ['POST', API + path, JSON.stringify(badan), param(ep, true, k)])).forEach((r) => catat(r, ep));

export function rebutanStok(data) {
    const i = exec.scenario.iterationInTest;
    pakaiSesi(i);
    tunggu(data.mulai);
    kirim('/me/orders', bodyPesanan(data.rebutan, i % 2 === 0), 'checkout', uuid());
}

export function kasirRebutan(data) {
    siapkanKasir();
    tunggu(data.mulai);
    for (let n = 0; n < 25; n++) {
        const res = kirim('/sales', { items: [{ product_id: data.rebutan, quantity: 1 }], payments: tunai(5000) }, 'kasir_jual', uuid());
        if (isi(res).code === 'STOCK_INSUFFICIENT') break;
    }
}

export function rebutanSaldo(data) {
    pakaiSesi(1180 + exec.scenario.iterationInTest);
    tunggu(data.mulai);
    serentak('/me/orders', bodyPesanan(data.saldo, true), [1, 2, 3, 4, 5].map(() => uuid()), 'checkout');
}

export function ulangCheckout(data) {
    const i = 300 + exec.scenario.iterationInTest;
    pakaiSesi(i);
    tunggu(data.mulai);
    serentak('/me/orders', bodyPesanan(data.biasa, true), Array(5).fill(`uji-f-${i}`), 'checkout');
}

export function ulangPenjualan(data) {
    siapkanKasir();
    tunggu(data.mulai);
    for (let n = 0; n < 5; n++) {
        serentak('/sales', { items: [{ product_id: data.biasa, quantity: 1 }], payments: tunai(1000) }, Array(5).fill(`uji-f-kasir${nomorKasir}-${n}`), 'kasir_jual');
    }
}

// Kode bayar pertama 300 anggota sekaligus: mengulang deadlock di wallet_pay_tokens (temuan 2).
export function terbitSerentak(data) {
    pakaiSesi(600 + exec.scenario.iterationInTest);
    tunggu(data.mulai);
    kirim('/me/pay-tokens', { pin: PIN }, 'kode_bayar_terbit');
}

export function rekonsiliasi() {
    pakaiSesi(TOTAL_ANGGOTA + 2);
    const d = isi(ambil('/wallets/reconciliation', 'rekonsiliasi')).data;
    console.log(`REKON|${JSON.stringify(d)}`);
}

export function handleSummary(data) {
    const v = (nama) => (data.metrics[nama] ? data.metrics[nama].values : null);
    const out = { skenario: SKENARIO, vus: VUS, detik: ['A', 'C'].includes(SKENARIO) ? HOLD : data.state.testRunDurationMs / 1000, jenis: {}, endpoint: {}, kode: {}, iterasi_batal: v('dropped_iterations') };
    for (const j of ['baca', 'transaksi', 'login']) out.jenis[j] = v(`dur{jenis:${j}}`);
    for (const ep of [...BACA, ...TRANSAKSI, 'login']) {
        const d = v(`dur{ep:${ep}}`);
        if (!d || !d.count) continue;
        out.endpoint[ep] = { n: d.count, p50: d.med, p95: d['p(95)'], p99: d['p(99)'], max: d.max };
        for (const k of KELAS) out.endpoint[ep][k] = (v(`hasil{ep:${ep},kelas:${k}}`) || { count: 0 }).count;
    }
    for (const ep of ['checkout', 'kasir_jual']) {
        for (const k of KODE) {
            const n = (v(`kode{ep:${ep},kode:${k}}`) || { count: 0 }).count;
            if (n) out.kode[`${ep}:${k}`] = n;
        }
    }
    return { [__ENV.KELUAR]: JSON.stringify(out, null, 1) };
}
