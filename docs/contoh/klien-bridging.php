<?php

/**
 * Contoh klien API bridging Koperasi RS Tk.II dr. Soepraoen (kontrak 0.8.0, docs/KONTRAK-INTEGRASI-PUSKOPAD.md).
 *
 * Butuh PHP 7.4 ke atas dengan ekstensi curl dan json; tanpa pustaka tambahan.
 *
 *   KOPERASI_BASE=https://dev.koperasi.example/api/bridging/v1 \
 *   KOPERASI_TOKEN='<token>' KOPERASI_LINGKUNGAN=sandbox \
 *   php klien-bridging.php <folder-data> [YYYY-MM]
 *
 * Data disimpan sebagai berkas JSON di <folder-data>, sebagai pengganti database. Di sistem sungguhan, ganti isi kelas
 * Penyimpanan dengan tabel database. Folder ini berisi data pribadi: letakkan di luar folder web dan batasi aksesnya.
 * Bulan (bawaan: bulan lalu, WIB) dipakai untuk daftar potongan dan laporan toko.
 */
class GalatBridging extends RuntimeException
{
    /** @var string */
    public $kode;

    public function __construct(string $pesan, int $status, string $kode)
    {
        parent::__construct($pesan, $status);
        $this->kode = $kode;
    }
}

class KlienBridging
{
    private const MAKS_PERCOBAAN = 5;

    /** @var string */
    private $base;

    /** @var string */
    private $token;

    public function __construct(string $base, string $token)
    {
        $this->base = rtrim($base, '/');
        $this->token = $token;
    }

    /**
     * GET dengan pengulangan. 429 menunggu `Retry-After`; gangguan jaringan, 502, 503, dan 504 menunggu makin lama.
     * Galat lain (401, 403, 404, 409, 422, 500) langsung dilempar, karena mengulang tidak akan membantu.
     */
    public function ambil(string $path, array $query = []): array
    {
        $url = $this->base.$path.($query ? '?'.http_build_query($query) : '');

        for ($percobaan = 1; ; $percobaan++) {
            $requestId = bin2hex(random_bytes(8));
            $tunggu = null;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$this->token, 'Accept: application/json', 'X-Request-Id: '.$requestId],
                CURLOPT_HEADERFUNCTION => function ($ch, string $baris) use (&$tunggu): int {
                    if (stripos($baris, 'Retry-After:') === 0) {
                        $tunggu = (int) trim(substr($baris, 12));
                    }

                    return strlen($baris);
                },
            ]);
            $isi = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $galatJaringan = curl_error($ch);
            unset($ch);

            $json = json_decode((string) $isi, true);
            if ($status === 200 && is_array($json)) {
                return $json;
            }

            if (in_array($status, [0, 429, 502, 503, 504], true) && $percobaan < self::MAKS_PERCOBAAN) {
                $detik = max(1, $tunggu ?? 5 * 2 ** ($percobaan - 1));
                fwrite(STDERR, "  $path: ".($status === 0 ? $galatJaringan : "HTTP $status").", mencoba lagi dalam $detik detik\n");
                sleep($detik);

                continue;
            }

            $kode = is_array($json) ? (string) ($json['code'] ?? '') : '';
            $pesan = is_array($json) ? (string) ($json['message'] ?? '') : $galatJaringan;
            throw new GalatBridging("GET $path gagal: HTTP $status $kode $pesan (X-Request-Id: $requestId)", $status, $kode);
        }
    }

    /**
     * Mengikuti kursor sampai halaman terakhir. Setiap halaman diserahkan ke $simpan.
     *
     * @return array meta halaman pertama
     */
    public function semuaHalaman(string $path, array $query, callable $simpan): array
    {
        $metaPertama = null;
        $kursor = null;

        do {
            $halaman = $this->ambil($path, $query + ['limit' => 500] + ($kursor === null ? [] : ['cursor' => $kursor]));
            $metaPertama = $metaPertama ?? $halaman['meta'];
            $simpan($halaman['data']);
            $kursor = $halaman['meta']['next_cursor'];
        } while ($halaman['meta']['has_more']);

        return $metaPertama;
    }
}

class Penyimpanan
{
    /** @var string */
    private $folder;

    public function __construct(string $folder)
    {
        if (! is_dir($folder) && ! mkdir($folder, 0700, true)) {
            throw new RuntimeException("Folder $folder tidak bisa dibuat.");
        }
        $this->folder = rtrim($folder, '/\\');
    }

    public function baca(string $nama): array
    {
        $berkas = "{$this->folder}/$nama.json";

        return is_file($berkas) ? json_decode((string) file_get_contents($berkas), true) : [];
    }

    /** Menulis ke berkas sementara lalu mengganti nama, agar berkas lama tetap utuh bila proses terputus. */
    public function tulis(string $nama, array $isi): void
    {
        $berkas = "{$this->folder}/$nama.json";
        $json = json_encode($isi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false || file_put_contents("$berkas.tmp", $json) === false || ! rename("$berkas.tmp", $berkas)) {
            throw new RuntimeException("Berkas $berkas tidak bisa ditulis.");
        }
    }
}

/** Data yang berubah sedikit demi sedikit: ambil hanya yang berubah sejak sinkron terakhir, simpan menurut `id`. */
function sinkronBertahap(KlienBridging $klien, Penyimpanan $data, string $nama, string $path): int
{
    $terakhir = $data->baca('_sinkron');
    $query = isset($terakhir[$nama]) ? ['updated_since' => $terakhir[$nama]] : [];
    $baris = $data->baca($nama);
    $jumlah = 0;

    $meta = $klien->semuaHalaman($path, $query, function (array $halaman) use (&$baris, &$jumlah): void {
        foreach ($halaman as $satu) {
            $baris[$satu['id']] = $satu;
            $jumlah++;
        }
    });

    // Waktu sinkron disimpan paling akhir: bila proses terputus sebelum ini, sinkron berikutnya mengulang dari waktu lama.
    $data->tulis($nama, $baris);
    $terakhir[$nama] = $meta['server_time'];
    $data->tulis('_sinkron', $terakhir);

    return $jumlah;
}

/** Data posisi saat ini: ambil semua halaman, lalu ganti seluruh salinan lama. */
function gantiSemua(KlienBridging $klien, Penyimpanan $data, string $nama, string $path, array $query = []): int
{
    $baris = [];
    $klien->semuaHalaman($path, $query, function (array $halaman) use (&$baris): void {
        $baris = array_merge($baris, $halaman);
    });
    $data->tulis($nama, $baris);

    return count($baris);
}

/** Data yang dikirim utuh tanpa halaman. */
function ambilUtuh(KlienBridging $klien, Penyimpanan $data, string $nama, string $path, array $query = []): int
{
    $isi = $klien->ambil($path, $query)['data'];
    $data->tulis($nama, $isi);

    return $isi === [] || isset($isi[0]) ? count($isi) : 1;
}

$base = (string) getenv('KOPERASI_BASE');
$token = (string) getenv('KOPERASI_TOKEN');
$lingkungan = (string) getenv('KOPERASI_LINGKUNGAN');
$bulan = $argv[2] ?? (new DateTimeImmutable('first day of last month', new DateTimeZone('Asia/Jakarta')))->format('Y-m');
if ($base === '' || $token === '' || $lingkungan === '' || ! isset($argv[1]) || ! preg_match('/^\d{4}-\d{2}$/', $bulan)) {
    fwrite(STDERR, "Pemakaian: KOPERASI_BASE=... KOPERASI_TOKEN=... KOPERASI_LINGKUNGAN=sandbox|production php {$argv[0]} <folder-data> [YYYY-MM]\n");
    exit(2);
}

$tugas = [
    // nama, cakupan, fungsi, path, parameter
    ['anggota', 'members', 'sinkronBertahap', '/members'],
    ['pangkat', 'members', 'ambilUtuh', '/master/ranks'],
    ['satker', 'members', 'ambilUtuh', '/master/satkers'],
    ['simpanan-saldo', 'savings', 'gantiSemua', '/savings/balances'],
    ['simpanan-mutasi', 'savings', 'sinkronBertahap', '/savings/transactions'],
    ['pinjaman', 'loans', 'sinkronBertahap', '/loans'],
    ['pinjaman-angsuran', 'loans', 'gantiSemua', '/loan-installments'],
    ['pinjaman-pembayaran', 'loans', 'sinkronBertahap', '/loan-payments'],
    ["potongan-$bulan", 'deductions', 'gantiSemua', '/deductions', ['period' => $bulan]],
    ["toko-rekap-$bulan", 'store', 'ambilUtuh', '/store/monthly', ['period' => $bulan]],
    ["toko-belanja-anggota-$bulan", 'store', 'ambilUtuh', '/store/member-purchases', ['period' => $bulan]],
    ["toko-barang-terjual-$bulan", 'store', 'ambilUtuh', '/store/products-sold', ['period' => $bulan]],
    ["toko-pembelian-$bulan", 'store', 'ambilUtuh', '/store/purchases', ['period' => $bulan]],
    ["toko-opname-$bulan", 'store', 'ambilUtuh', '/store/stocktakes', ['period' => $bulan]],
    ['toko-persediaan', 'store', 'gantiSemua', '/store/stock'],
    ['toko-penjualan', 'store', 'sinkronBertahap', '/store/sales'],
    ['kredit', 'store', 'sinkronBertahap', '/store/credits'],
    ['kredit-angsuran', 'store', 'gantiSemua', '/store/credit-installments'],
    ['kredit-pembayaran', 'store', 'sinkronBertahap', '/store/credit-payments'],
    ['kredit-limit', 'store', 'ambilUtuh', '/store/credit-limits'],
];

try {
    $klien = new KlienBridging($base, $token);
    $data = new Penyimpanan($argv[1]);
    $ping = $klien->ambil('/ping')['data'];
    if ($ping['environment'] !== $lingkungan) {
        throw new RuntimeException("Token ini untuk lingkungan {$ping['environment']}, bukan $lingkungan.");
    }
    echo "Terhubung sebagai {$ping['client']} ({$ping['environment']}), kontrak {$ping['api_version']}, token berlaku sampai {$ping['token_expires_at']}\n";

    foreach ($tugas as $satu) {
        [$nama, $cakupan, $fungsi, $path] = $satu;
        if (! in_array($cakupan, $ping['scopes'], true)) {
            echo "LEWAT  $nama: token tidak punya cakupan $cakupan\n";

            continue;
        }

        try {
            $jumlah = isset($satu[4]) ? $fungsi($klien, $data, $nama, $path, $satu[4]) : $fungsi($klien, $data, $nama, $path);
            echo "OK     $nama: $jumlah baris\n";
        } catch (GalatBridging $e) {
            // Periode belum selesai atau belum ada daftar potongannya: bukan galat, coba lagi di sinkron berikutnya.
            if ($e->kode !== 'PERIOD_NOT_CLOSED' && ! ($e->kode === 'NOT_FOUND' && $path === '/deductions')) {
                throw $e;
            }
            echo "BELUM  $nama: {$e->getMessage()}\n";
        }
    }
} catch (RuntimeException $e) {
    fwrite(STDERR, 'GAGAL  '.$e->getMessage()."\n");
    exit(1);
}
