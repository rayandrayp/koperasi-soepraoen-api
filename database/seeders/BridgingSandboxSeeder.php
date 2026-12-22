<?php

namespace Database\Seeders;

use App\Enums\MembershipStatus;
use App\Enums\MemberStatus;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Models\Member;
use App\Models\Rank;
use App\Models\Satker;
use App\Models\WorkUnit;
use App\Services\MemberService;
use App\Services\SavingsLedger;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Data sintetis untuk instans dev/sandbox API bridging (docs/RENCANA-BRIDGING.md §6.2): data demo ditambah
 * 40 anggota, sehingga ada 50 anggota dengan keempat status keanggotaan, NRP 18 digit maupun pendek, sebagian
 * tanpa ID Pelanggan USIPA, tanpa pangkat, atau tanpa satker. Anggota sandbox juga diberi simpanan: pokok pendaftaran,
 * saldo awal wajib (dan sukarela untuk sebagian) bertanggal sebulan lalu, setoran sukarela hari ini, dan satu koreksi.
 * Ditolak di production; tidak dijalankan dua kali.
 *
 *     php artisan db:seed --class=BridgingSandboxSeeder
 */
class BridgingSandboxSeeder extends Seeder
{
    public const SANDBOX_SATKER = 'Satker Uji Sandbox';

    private const FIRST_NAMES = ['Ahmad', 'Bambang', 'Dian', 'Endang', 'Ferry', 'Hendra', 'Ika', 'Kartika', 'Lukman', 'Maya'];

    private const LAST_NAMES = ['Saputra', 'Wijaya', 'Rahmawati', 'Hidayat'];

    public function run(MemberService $members, SavingsLedger $ledger): void
    {
        if (app()->isProduction() || config('koperasi.bridging.environment') === 'production') {
            throw new RuntimeException('BridgingSandboxSeeder tidak boleh dijalankan di production.');
        }

        $this->call(DemoSeeder::class);

        if (Member::query()->where('member_number', self::memberNumber(0))->exists()) {
            $this->command?->warn('Data sandbox bridging sudah ada; dilewati.');

            return;
        }

        DB::transaction(function () use ($members, $ledger) {
            $satkers = [
                Satker::query()->where('name', UsipaReferenceSeeder::SATKERS[0])->value('id'),
                Satker::query()->firstOrCreate(['name' => self::SANDBOX_SATKER], ['is_active' => true])->id,
            ];
            $workUnit = WorkUnit::query()->firstOrCreate(['name' => 'Staf Umum'], ['is_active' => true])->id;
            $ranks = Rank::query()->orderBy('sort_order')->pluck('id')->all();
            $membership = MembershipStatus::cases();

            $created = [];
            for ($i = 0; $i < 40; $i++) {
                // Tiap kelompok 10 anggota: 7 aktif, lalu mutasi, pensiun, meninggal.
                $status = $i % 10 < 7 ? MembershipStatus::Active : $membership[$i % 10 - 6];

                $created[$i] = $members->create([
                    'member_number' => self::memberNumber($i),
                    'usipa_customer_id' => $i % 4 === 3 ? null : sprintf('SBX%05d', $i + 1),
                    'name' => self::FIRST_NAMES[$i % 10].' '.self::LAST_NAMES[intdiv($i, 10)],
                    'rank_id' => $i % 9 === 8 ? null : $ranks[$i % count($ranks)],
                    'work_unit_id' => $workUnit,
                    'satker_id' => $i % 7 === 6 ? null : $satkers[$i % 2],
                    'phone' => $i % 3 === 0 ? sprintf('0812000%05d', $i + 1) : null,
                    'status' => $status === MembershipStatus::Active ? MemberStatus::Active : MemberStatus::Inactive,
                    'membership_status' => $status,
                    'joined_at' => now()->subMonths(6 + $i * 3)->toDateString(),
                    'salary_deduction_amount' => 100000,
                ], withPassword: false, recordPrincipal: true)['member'];
            }

            $this->seedSavings($ledger, $created);
        });

        $this->command?->info('Data sandbox bridging dibuat: 40 anggota tambahan (total 50 dengan data demo) beserta simpanannya.');
    }

    /**
     * @param  array<int, Member>  $members
     */
    private function seedSavings(SavingsLedger $ledger, array $members): void
    {
        // Saldo awal bertanggal sebulan lalu agar `as_of` lampau menghasilkan angka berbeda dari saldo saat ini.
        $previous = Carbon::getTestNow();
        Carbon::setTestNow(now()->subMonth());
        try {
            foreach ($members as $i => $member) {
                $account = $member->savingsAccount;
                $ledger->record($account, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 50000 * ($i % 12 + 1), null, 'Simpanan wajib dari sistem lama (sandbox)');
                if ($i % 3 === 0) {
                    $ledger->record($account, SavingKind::Sukarela, SavingsTransactionType::OpeningBalance, 25000 * ($i + 1), null, 'Simpanan sukarela dari sistem lama (sandbox)');
                }
            }
        } finally {
            Carbon::setTestNow($previous);
        }

        foreach ($members as $i => $member) {
            if ($i % 5 === 0) {
                $deposit = $ledger->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, 100000, null, 'Setoran sukarela (sandbox)');
                if ($i === 0) {
                    $ledger->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Reversal, -100000, null, 'Koreksi: setoran tercatat ganda (sandbox)', reversed: $deposit);
                }
            }
        }
    }

    /** NRP sintetis: separuh 18 digit (format NIP), separuh 8 digit. */
    public static function memberNumber(int $i): string
    {
        return $i % 2 === 0
            ? sprintf('1990%02d%02d2020%02d1%03d', $i % 12 + 1, $i % 28 + 1, $i % 12 + 1, $i)
            : (string) (22010000 + $i);
    }
}
