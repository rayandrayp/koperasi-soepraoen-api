<?php

namespace App\Services;

use App\Enums\LoanStatus;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Http\Support\LocalDate;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\Member;
use App\Models\SavingsTransaction;
use Illuminate\Support\Carbon;

/**
 * Isi berkas impor USIPA (E3). Susunan dan teks judul kolom mengikuti template resmi USIPA
 * (diunduh dari menu Import USIPA, 2026-12-22); jangan diubah tanpa membandingkan template terbaru.
 */
class UsipaExportService
{
    public const MEMBERS_ACTION = 'usipa_export.members';

    public const SAVINGS_ACTION = 'usipa_export.savings';

    public const LOANS_ACTION = 'usipa_export.loans';

    /** Template_Import_Anggota.xls, baris 1. */
    public const MEMBER_HEADERS = [
        'Nama Anggota', 'Email', 'Pangkat', 'NRP/No Anggota', 'Satker', 'Tempat Lahir',
        'Tanggal Lahir', 'Alamat', 'Jenis Kelamin', 'Agama', 'Telepon', 'Limit USIPA',
    ];

    /** Template_Import_Simpanan.xlsx, baris 1. */
    public const SAVINGS_HEADERS = [
        'ID Pelanggan (Tidak Boleh Dirubah)', 'Nama (Tidak Boleh Dirubah)', 'NRP/No Anggota (Tidak Boleh Dirubah)',
        'Pangkat (Tidak Boleh Dirubah)', 'Status Keanggotaan (Tidak Boleh Dirubah)',
        'Simpanan Pokok', 'Simpanan Wajib', 'Simpanan Sukarela', 'Tanggal (YYYY-MM-DD)',
    ];

    /** Template_Import_Pinjaman_dan_Angsuran.xlsx, sheet pertama baris 4 (baris 1–3 judul dan petunjuk). */
    public const LOAN_HEADERS = [
        'Pilih Anggota / ID Pelanggan (Dropdown: NRP / Nama)', 'Nama Anggota (Otomatis)', 'NRP / No Anggota (Otomatis)',
        'Pangkat (Otomatis)', 'Tanggal Pengajuan (YYYY-MM-DD)', 'Jumlah Pinjaman', 'Tenor (Bulan)', 'Bunga (%)',
        'Total Bunga (Otomatis)', 'Tenor Sudah Dibayar (Bulan)', 'Sisa Pokok (Otomatis / Manual)',
        'Sisa Bunga (Otomatis / Manual)', 'Biaya Administrasi (Otomatis / Manual)', 'Biaya Asuransi (Otomatis / Manual)',
        'Metode Asuransi (Potong Pencairan / Angsuran)', 'Sisa Asuransi (Otomatis / Manual)', 'Pencairan Bersih (Otomatis)',
        'Jenis Bayar (Bayar Sendiri / Potong Gaji)',
    ];

    /** Sheet "Data Anggota" template pinjaman, baris 1. */
    public const LOAN_MEMBER_HEADERS = ['NO', 'Id Pelanggan', 'Nama', 'NRP', 'Pangkat', 'Satker', 'Status Anggota', 'Pilihan Lengkap'];

    /** Nilai status keanggotaan di USIPA (dropdown status dan sheet "Data Anggota"). */
    private const USIPA_STATUS = [
        'active' => 'aktif',
        'mutation' => 'mutasi',
        'retired' => 'pensiun',
        'deceased' => 'meninggal_dunia',
    ];

    public function __construct(private readonly LoanCalculator $calculator) {}

    /** Waktu unduhan berkas anggota terakhir; batas bawah bawaan "anggota baru sejak unggahan terakhir". */
    public function lastMembersExport(): ?Carbon
    {
        $at = AuditLog::query()->where('action', self::MEMBERS_ACTION)->latest('id')->value('created_at');

        return $at === null ? null : Carbon::parse($at);
    }

    /**
     * Anggota yang dibuat sejak `$since` (null = semua), urut tanggal dibuat.
     * Limit USIPA = plafon pinjaman aplikasi (paling sedikit plafon_base). Data pribadi yang tidak disimpan dibiarkan kosong.
     *
     * @return list<list<string|int>>
     */
    public function memberRows(?Carbon $since): array
    {
        return array_values(Member::query()
            ->with(['rank', 'satker', 'savingsAccount'])
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->map(fn (Member $m) => [
                $m->name, '', $m->rank->name ?? '', $m->member_number, $m->satker->name ?? '', '',
                '', '', '', '', $m->phone ?? '', $this->calculator->plafon($m->savingsAccount->total()),
            ])
            ->all());
    }

    /**
     * Setoran simpanan per anggota pada periode `YYYY-MM` (bukan saldo: USIPA mencatat isi berkas sebagai setoran).
     * Potong gaji masuk ke periode daftar potongannya; setoran lain dan koreksi masuk ke bulan pencatatannya (WIB).
     * Saldo awal tidak ikut. Anggota tanpa setoran tidak ditulis.
     *
     * @return list<list<string|int>>
     */
    public function savingsRows(string $period): array
    {
        [$start, $end] = $this->periodRange($period);

        $sums = SavingsTransaction::query()
            ->leftJoin('savings_loan_postings', function ($join) {
                $join->on('savings_loan_postings.id', '=', 'savings_transactions.reference_id')
                    ->where('savings_transactions.reference_type', '=', 'savings_loan_posting');
            })
            ->where('savings_transactions.type', '!=', SavingsTransactionType::OpeningBalance->value)
            ->where(fn ($q) => $q
                ->where('savings_loan_postings.period', $period)
                ->orWhere(fn ($q) => $q->whereNull('savings_loan_postings.id')
                    ->whereBetween('savings_transactions.created_at', [$start, $end])))
            ->groupBy('savings_transactions.savings_account_id', 'savings_transactions.kind')
            ->select('savings_transactions.savings_account_id', 'savings_transactions.kind')
            ->selectRaw('SUM(savings_transactions.amount) AS total')
            ->toBase()->get();

        /** @var array<int, array<string, int>> $byAccount */
        $byAccount = [];
        foreach ($sums as $sum) {
            $byAccount[(int) $sum->savings_account_id][(string) $sum->kind] = (int) $sum->total;
        }

        $date = min(Carbon::parse($period.'-01')->endOfMonth()->toDateString(), LocalDate::today());

        return array_values(Member::query()
            ->with(['rank', 'savingsAccount'])
            ->whereHas('savingsAccount', fn ($q) => $q->whereIn('id', array_keys($byAccount)))
            ->orderBy('member_number')
            ->get()
            ->map(function (Member $m) use ($byAccount, $date) {
                $kinds = $byAccount[$m->savingsAccount->id];
                $amounts = array_map(fn (SavingKind $k) => $kinds[$k->value] ?? 0, SavingKind::cases());

                return array_sum(array_map('abs', $amounts)) === 0 ? null : [
                    $m->usipa_customer_id ?? '', $m->name, $m->member_number, $m->rank->name ?? '',
                    $m->membership_status->label(), ...$amounts, $date,
                ];
            })
            ->filter()->all());
    }

    /**
     * Pinjaman yang dicairkan pada periode `YYYY-MM` (WIB), beserta posisi angsurannya saat berkas dibuat.
     * Aplikasi tidak memungut asuransi (0, metode Potong Pencairan); semua pinjaman diangsur potong gaji (PG).
     *
     * @return list<list<string|int|float>>
     */
    public function loanRows(string $period): array
    {
        [$start, $end] = $this->periodRange($period);

        return array_values(Loan::query()
            ->with(['member.rank'])
            ->withSum('installments as total_interest', 'interest')
            ->withCount(['installments as paid_installments' => fn ($q) => $q->whereNotNull('paid_at')])
            ->whereIn('status', [LoanStatus::Active->value, LoanStatus::PaidOff->value])
            ->whereBetween('disbursed_at', [$start, $end])
            ->orderBy('disbursed_at')->orderBy('id')
            ->get()
            ->map(function (Loan $loan) {
                $member = $loan->member;
                $interest = (int) $loan->getAttribute('total_interest');

                return [
                    $this->memberChoice($member), $member->name, $member->member_number, $member->rank->name ?? '',
                    $loan->submitted_at->setTimezone((string) config('koperasi.timezone'))->toDateString(),
                    $loan->amount, $loan->tenor, $loan->interest_rate_bp / 100, $interest,
                    (int) $loan->getAttribute('paid_installments'),
                    $loan->amount - $loan->principal_paid, $interest - $loan->interest_paid,
                    $loan->admin_fee, 0, 'Potong Pencairan', 0, $loan->amount - $loan->admin_fee,
                    'Potong Gaji (PG)',
                ];
            })
            ->all());
    }

    /**
     * Sheet "Data Anggota" template pinjaman: daftar pilihan kolom A, semua anggota urut nama.
     *
     * @return list<list<string|int>>
     */
    public function loanMemberRows(): array
    {
        return array_values(Member::query()
            ->with(['rank', 'satker'])
            ->orderBy('name')->orderBy('id')
            ->get()
            ->map(fn (Member $m, int $i) => [
                $i + 1, $m->usipa_customer_id ?? '', $m->name, $m->member_number, $m->rank->name ?? '',
                $m->satker->name ?? '', self::USIPA_STATUS[$m->membership_status->value], $this->memberChoice($m),
            ])
            ->all());
    }

    /**
     * Teks pilihan anggota seperti di USIPA: "NRP - Nama (Pangkat) [ID: id pelanggan]".
     * Tanpa ID pelanggan, bagian "[ID: …]" tidak ditulis (anggota belum terdaftar di USIPA).
     */
    public function memberChoice(Member $member): string
    {
        return $member->member_number.' - '.$member->name.' ('.($member->rank->name ?? '').')'
            .($member->usipa_customer_id !== null ? ' [ID: '.$member->usipa_customer_id.']' : '');
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodRange(string $period): array
    {
        $first = Carbon::parse($period.'-01')->toDateString();

        return [LocalDate::startOfDayUtc($first), LocalDate::endOfDayUtc(Carbon::parse($first)->endOfMonth()->toDateString())];
    }
}
