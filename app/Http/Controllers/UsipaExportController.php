<?php

namespace App\Http\Controllers;

use App\Http\Requests\UsipaExport\UsipaLoansExportRequest;
use App\Http\Requests\UsipaExport\UsipaMembersExportRequest;
use App\Http\Requests\UsipaExport\UsipaSavingsExportRequest;
use App\Http\Support\CsvExport;
use App\Http\Support\Export\ImportFileWriter;
use App\Http\Support\LocalDate;
use App\Services\AuditLogger;
use App\Services\UsipaExportService;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Berkas untuk diunggah ke fitur Import USIPA (PUSKOPAD). Hanya admin; setiap unduhan dicatat di audit log
 * (`usipa_export.members`, `usipa_export.savings`, `usipa_export.loans`).
 */
class UsipaExportController extends Controller
{
    public function __construct(
        private readonly UsipaExportService $usipa,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Unduh anggota baru untuk USIPA (CSV)
     *
     * Susunan kolom template Import Anggota USIPA: Nama Anggota, Email, Pangkat, NRP/No Anggota, Satker, Tempat Lahir,
     * Tanggal Lahir, Alamat, Jenis Kelamin, Agama, Telepon, Limit USIPA. Email dan data pribadi tidak disimpan aplikasi,
     * jadi kosong. Limit USIPA = plafon pinjaman anggota menurut aturan pinjaman saat ini.
     */
    public function members(UsipaMembersExportRequest $request): Response
    {
        Gate::authorize('viewReports');

        $since = $request->filled('since')
            ? LocalDate::startOfDayUtc($request->string('since')->value())
            : $this->usipa->lastMembersExport();
        $rows = $this->usipa->memberRows($since);

        $this->audit->record(UsipaExportService::MEMBERS_ACTION, null, null, [
            'since' => $since?->toIso8601String(),
            'rows' => count($rows),
        ]);

        return CsvExport::download('usipa-anggota-baru-'.LocalDate::today().'.csv', UsipaExportService::MEMBER_HEADERS, $rows);
    }

    /**
     * Unduh setoran simpanan untuk USIPA
     *
     * Susunan kolom template Import Simpanan USIPA. Nilai = **setoran** pokok/wajib/sukarela pada periode itu, bukan saldo,
     * karena USIPA mencatat isi berkas sebagai setoran (admin memilih metode Kas/Bank saat impor). Simpanan wajib potong gaji
     * masuk ke periode daftar potongannya; setoran lain dan koreksi ke bulan pencatatannya. Saldo awal tidak ikut.
     * Anggota tanpa setoran tidak ditulis. Tanggal = akhir periode (paling lambat hari ini).
     */
    public function savings(UsipaSavingsExportRequest $request): Response
    {
        Gate::authorize('viewReports');

        $period = $request->string('period')->value();
        $format = $request->string('format', 'xlsx')->value();
        $rows = $this->usipa->savingsRows($period);

        $this->audit->record(UsipaExportService::SAVINGS_ACTION, null, null, [
            'period' => $period,
            'format' => $format,
            'rows' => count($rows),
        ]);

        $filename = "usipa-simpanan-{$period}.{$format}";

        return $format === 'csv'
            ? CsvExport::download($filename, UsipaExportService::SAVINGS_HEADERS, $rows)
            : ImportFileWriter::download($filename, [
                ['name' => 'Template Import Simpanan', 'headers' => UsipaExportService::SAVINGS_HEADERS, 'rows' => $rows],
            ]);
    }

    /**
     * Unduh pinjaman untuk USIPA (Excel)
     *
     * Template Import Pinjaman & Angsuran USIPA: sheet "Input Pinjaman & Angsuran" (baris 1–3 judul dan petunjuk,
     * baris 4 judul kolom, data mulai baris 5) dan sheet "Data Anggota". Berisi pinjaman yang dicairkan pada periode itu
     * beserta posisi angsurannya saat berkas dibuat. Asuransi 0 (aplikasi tidak memungut asuransi); Jenis Bayar = Potong Gaji (PG).
     * Kolom A = "NRP - Nama (Pangkat) [ID: id pelanggan]"; tanpa ID pelanggan USIPA, bagian "[ID: …]" tidak ditulis.
     */
    public function loans(UsipaLoansExportRequest $request): Response
    {
        Gate::authorize('viewReports');

        $period = $request->string('period')->value();
        $rows = $this->usipa->loanRows($period);

        $this->audit->record(UsipaExportService::LOANS_ACTION, null, null, [
            'period' => $period,
            'rows' => count($rows),
        ]);

        return ImportFileWriter::download("usipa-pinjaman-{$period}.xlsx", [
            [
                'name' => 'Input Pinjaman & Angsuran',
                'intro' => [
                    'TEMPLATE IMPORT PINJAMAN & REKAP ANGSURAN (PUSKOPAD)',
                    'Dibuat dari aplikasi koperasi: pinjaman yang dicairkan pada periode '.$period.'.',
                    'Format tanggal YYYY-MM-DD. Jenis Bayar: Potong Gaji (PG).',
                ],
                'headers' => UsipaExportService::LOAN_HEADERS,
                'rows' => $rows,
            ],
            ['name' => 'Data Anggota', 'headers' => UsipaExportService::LOAN_MEMBER_HEADERS, 'rows' => $this->usipa->loanMemberRows()],
        ]);
    }
}
