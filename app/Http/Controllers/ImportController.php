<?php

namespace App\Http\Controllers;

use App\Enums\ImportType;
use App\Http\Requests\Import\CommitImportRequest;
use App\Http\Requests\Import\ListImportRowsRequest;
use App\Http\Requests\Import\ListImportsRequest;
use App\Http\Requests\Import\StoreImportRequest;
use App\Http\Resources\ImportBatchResource;
use App\Http\Resources\ImportRowResource;
use App\Http\Support\ListQuery;
use App\Models\ImportBatch;
use App\Models\User;
use App\Services\ImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ImportController extends Controller
{
    public function __construct(private readonly ImportService $imports) {}

    /**
     * Riwayat impor
     */
    public function index(ListImportsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ImportBatch::class);

        $query = ImportBatch::query()
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')->value()))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->value()));

        return ImportBatchResource::collection(ListQuery::sort($query, $request, '-created_at')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Unggah impor produk
     *
     * Kolom wajib: `sku, nama, kategori, satuan, harga_beli, harga_jual`. Opsional: `barcode`
     * (beberapa dipisah `|`), `stok_awal`, `stok_minimum`. Membuat batch draft untuk dipratinjau; belum ada data yang disimpan.
     */
    public function storeProducts(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::Products);
    }

    /**
     * Unggah impor anggota
     *
     * Kolom wajib: `no_anggota` (NRP/NIP/No Anggota USIPA, 1–18 angka; jadi username login), `nama, unit_kerja, tanggal_bergabung`.
     * Opsional: `no_hp`, `potong_gaji`, `status` (`aktif`/`nonaktif`), `id_pelanggan_usipa`, `pangkat`, `satker` (keduanya harus ada di master),
     * `status_keanggotaan` (`aktif`/`mutasi`/`pensiun`/`meninggal dunia`; meninggal dunia = akun nonaktif). Akun hasil impor belum punya password;
     * terbitkan lewat reset password anggota.
     */
    public function storeMembers(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::Members);
    }

    /**
     * Unggah impor saldo awal
     *
     * Kolom wajib: `no_anggota, saldo, tanggal_cutoff`. Satu anggota hanya sekali mendapat saldo awal;
     * koreksi sesudahnya lewat penyesuaian saldo. Commit wajib `control_total` dan ditolak
     * `RECONCILIATION_MISMATCH` bila ada baris bermasalah atau total berbeda.
     */
    public function storeOpeningBalances(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::OpeningBalances);
    }

    /**
     * Unggah impor simpanan awal
     *
     * Simpanan anggota lama dari sistem lama. Kolom wajib: `no_anggota, pokok, wajib, sukarela, tanggal_cutoff`
     * (nominal 0 boleh). Tiap jenis simpanan hanya sekali mendapat saldo awal, dan simpanan pokok ditolak bila
     * anggota sudah punya simpanan pokok. Commit wajib `control_total` (total semua jenis) dan ditolak
     * `RECONCILIATION_MISMATCH` bila ada baris bermasalah atau total berbeda.
     */
    public function storeOpeningSavings(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::OpeningSavings);
    }

    /**
     * Unggah impor pinjaman berjalan
     *
     * Pinjaman yang masih berjalan di sistem lama. Kolom wajib: `no_anggota, nominal, tenor, bunga_persen`
     * (flat per bulan, mis. `1` atau `1,5`), `periode_angsuran_pertama` (YYYY-MM), `angsuran_terbayar`,
     * `sisa_pokok`, `tanggal_cair`. Opsional: `no_pinjaman_lama`, `keperluan`.
     * Jadwal dibentuk ulang: pokok terbayar dibagi ke angsuran yang sudah dibayar, sisa pokok ke angsuran
     * sisanya, bunga flat dari nominal. Satu anggota hanya boleh punya satu pinjaman berjalan.
     * Commit wajib `control_total` (total sisa pokok) dan ditolak `RECONCILIATION_MISMATCH` bila ada baris
     * bermasalah atau total berbeda.
     */
    public function storeOpeningLoans(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::OpeningLoans);
    }

    /**
     * Unggah impor kredit belanja lama
     *
     * Kredit belanja yang masih berjalan di PUSKOPAD (posisi 31 Desember 2026). Kolom wajib: `no_anggota`,
     * `tanggal_kredit` (YYYY-MM-DD), `nominal`, `tenor` (1–60), `jasa_persen` (flat per bulan dari pokok, mis. `1`),
     * `periode_angsuran_pertama` (YYYY-MM), `angsuran_terbayar`, `sisa_pokok`. Opsional: `no_kredit_lama` (unik).
     * Jadwal dibentuk ulang seperti impor pinjaman; angsuran terbayar dicatat sebagai pembayaran `migration`.
     * Angsuran belum dibayar yang periodenya sudah lewat langsung menjadi tunggakan. Limit kredit tidak diperiksa.
     * Commit wajib `control_total` (total sisa pokok) dan ditolak `RECONCILIATION_MISMATCH` bila ada baris
     * bermasalah atau total berbeda.
     */
    public function storeOpeningStoreCredits(StoreImportRequest $request): JsonResponse
    {
        return $this->store($request, ImportType::OpeningStoreCredits);
    }

    /**
     * Ringkasan impor
     */
    public function show(ImportBatch $import): ImportBatchResource
    {
        Gate::authorize('view', $import);

        return new ImportBatchResource($import);
    }

    /**
     * Pratinjau baris impor
     */
    public function rows(ListImportRowsRequest $request, ImportBatch $import): AnonymousResourceCollection
    {
        Gate::authorize('view', $import);

        $query = $import->rows()->getQuery()->reorder()
            ->when($request->has('is_valid'), fn ($q) => $q->where('is_valid', $request->boolean('is_valid')));

        return ImportRowResource::collection(ListQuery::sort($query, $request, 'row_number')->paginate(ListQuery::perPage($request)));
    }

    /**
     * Unduh baris bermasalah (CSV)
     */
    public function invalidRows(ImportBatch $import): Response
    {
        Gate::authorize('view', $import);

        return response($this->imports->invalidRowsCsv($import), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"impor-{$import->id}-bermasalah.csv\"",
        ]);
    }

    /**
     * Proses impor
     *
     * Menyimpan semua baris valid dalam satu transaksi; baris bermasalah dilewati (kecuali impor saldo awal, simpanan awal, dan pinjaman lama,
     * yang wajib bersih dan cocok dengan `control_total`: `RECONCILIATION_MISMATCH`, 422).
     * Error: `IMPORT_ALREADY_COMMITTED`, `IMPORT_CANCELLED` (409), `IMPORT_STALE` (409, data berubah sejak pratinjau), `IMPORT_EMPTY` (422).
     */
    public function commit(CommitImportRequest $request, ImportBatch $import): ImportBatchResource
    {
        Gate::authorize('update', $import);

        /** @var User $user */
        $user = $request->user();

        $controlTotal = $request->validated('control_total');

        return new ImportBatchResource($this->imports->commit($import, $user, $controlTotal === null ? null : (int) $controlTotal));
    }

    /**
     * Batalkan impor
     */
    public function cancel(ImportBatch $import): ImportBatchResource
    {
        Gate::authorize('update', $import);

        return new ImportBatchResource($this->imports->cancel($import));
    }

    private function store(StoreImportRequest $request, ImportType $type): JsonResponse
    {
        Gate::authorize('create', ImportBatch::class);

        /** @var User $user */
        $user = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('file');

        return (new ImportBatchResource($this->imports->create($type, $file, $user)))
            ->response()
            ->setStatusCode(201);
    }
}
