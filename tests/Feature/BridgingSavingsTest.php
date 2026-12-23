<?php

use App\Enums\BridgingScope;
use App\Enums\MembershipStatus;
use App\Enums\Role;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Models\IntegrationAccessLog;
use App\Models\Member;
use App\Models\SavingsTransaction;
use App\Services\SavingsLedger;
use Database\Seeders\BridgingSandboxSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config([
        'koperasi.bridging.enabled' => true,
        'koperasi.bridging.environment' => 'sandbox',
        'koperasi.savings_loan.min_amount' => 500000,
        'koperasi.savings_loan.plafon_base' => 500000,
        'koperasi.savings_loan.plafon_multiplier' => 5,
        'koperasi.savings_loan.plafon_max' => 25000000,
        'koperasi.savings_loan.plafon_rounding' => 100000,
    ]);
    $this->token = integrationToken(integrationClient(), [BridgingScope::Savings]);
});

function savingsEntry(Member $member, SavingKind $kind, SavingsTransactionType $type, int $amount, string $at, ?SavingsTransaction $reversed = null): SavingsTransaction
{
    test()->travelTo($at);

    return DB::transaction(fn () => app(SavingsLedger::class)->record($member->savingsAccount->refresh(), $kind, $type, $amount, null, 'Uji bridging', reversed: $reversed));
}

/**
 * Semua halaman sebuah endpoint bridging berkursor.
 *
 * @param  array<string, string|int>  $query
 * @param  (callable(int): void)|null  $afterPage  dijalankan sesudah tiap halaman (nomor halaman mulai 1)
 * @return list<list<int>> id per halaman
 */
function syncBridging(string $token, string $path, array $query, string $idKey = 'id', ?callable $afterPage = null): array
{
    $pages = [];
    $cursor = null;

    do {
        $response = test()->withToken($token)
            ->getJson("/api/bridging/v1/{$path}?".http_build_query([...$query, ...($cursor === null ? [] : ['cursor' => $cursor])]))
            ->assertOk();
        $pages[] = array_column($response->json('data'), $idKey);
        $cursor = $response->json('meta.next_cursor');
        expect($response->json('meta.has_more'))->toBe($cursor !== null);
        if ($afterPage !== null) {
            $afterPage(count($pages));
        }
    } while ($cursor !== null && count($pages) < 20);

    return $pages;
}

it('mengirim saldo saat ini sama dengan laporan simpanan dan saldo as_of dari ledger', function () {
    $budi = Member::factory()->create(['member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001', 'name' => 'Budi']);
    $dewi = Member::factory()->create(['member_number' => 'SPR-0002', 'membership_status' => MembershipStatus::Retired]);
    $kosong = Member::factory()->create(['member_number' => 'SPR-0003']);

    savingsEntry($budi, SavingKind::Pokok, SavingsTransactionType::OpeningBalance, 100000, '2026-11-30 03:00:00');
    savingsEntry($budi, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 300000, '2026-11-30 03:00:00');
    // 23:30 WIB 10 Desember masih termasuk posisi 10 Desember; 00:30 WIB 11 Desember tidak.
    $late = savingsEntry($budi, SavingKind::Sukarela, SavingsTransactionType::Deposit, 50000, '2026-12-10 16:30:00');
    savingsEntry($budi, SavingKind::Sukarela, SavingsTransactionType::Deposit, 70000, '2026-12-10 17:30:00');
    savingsEntry($budi, SavingKind::Sukarela, SavingsTransactionType::Reversal, -50000, '2026-12-12 02:00:00', $late);
    savingsEntry($dewi, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 200000, '2026-12-01 02:00:00');
    $this->travelTo('2026-12-22 03:00:00');

    $current = $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances')
        ->assertOk()
        ->assertJsonPath('meta.as_of', null)
        ->assertJsonPath('meta.server_time', '2026-12-22T03:00:00Z')
        ->assertJsonPath('data.0', ['member_id' => $budi->id, 'member_number' => 'SPR-0001', 'usipa_customer_id' => 'PLG001', 'name' => 'Budi', 'pokok' => 100000, 'wajib' => 300000, 'sukarela' => 70000, 'total' => 470000, 'usipa_limit' => 2300000])
        ->assertJsonPath('data.2', ['member_id' => $kosong->id, 'member_number' => 'SPR-0003', 'usipa_customer_id' => $kosong->usipa_customer_id, 'name' => $kosong->name, 'pokok' => 0, 'wajib' => 0, 'sukarela' => 0, 'total' => 0, 'usipa_limit' => 500000])
        ->json('data');

    $this->actingAs(userWithRole(Role::Admin));
    $report = collect($this->getJson('/api/v1/savings?per_page=100')->assertOk()->json('data'))->keyBy('member.id');
    foreach ($current as $row) {
        expect([$row['pokok'], $row['wajib'], $row['sukarela'], $row['total']])
            ->toBe([...array_values($report[$row['member_id']]['balances']), $report[$row['member_id']]['total']]);
    }

    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?as_of=2026-12-10')
        ->assertOk()
        ->assertJsonPath('meta.as_of', '2026-12-10')
        ->assertJsonPath('data.0.sukarela', 50000)
        ->assertJsonPath('data.0.total', 450000)
        ->assertJsonPath('data.1.wajib', 200000);
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?as_of=2026-11-29')
        ->assertJsonPath('data.0.total', 0);
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?as_of=2026-12-22')
        ->assertJsonPath('data.0.total', 470000);
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?as_of=2026-12-23')
        ->assertUnprocessable()->assertJsonValidationErrors('as_of');

    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?membership_status=retired')
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.member_id', $dewi->id);

    $byPage = syncBridging($this->token, 'savings/balances', ['limit' => 2], 'member_id');
    expect($byPage)->toBe([[$budi->id, $dewi->id], [$kosong->id]]);
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?cursor=rusak')
        ->assertUnprocessable()->assertJsonValidationErrors('cursor');
});

it('menyinkronkan mutasi simpanan bertahap tanpa melewatkan mutasi baru di tengah sinkron', function () {
    $budi = Member::factory()->create(['member_number' => 'SPR-0001']);
    $dewi = Member::factory()->create(['member_number' => 'SPR-0002']);
    $first = savingsEntry($budi, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 300000, '2026-12-01 03:00:00');
    savingsEntry($dewi, SavingKind::Wajib, SavingsTransactionType::OpeningBalance, 200000, '2026-12-01 03:00:00');
    $deposit = savingsEntry($budi, SavingKind::Sukarela, SavingsTransactionType::Deposit, 50000, '2026-12-05 03:00:00');
    $this->travelTo('2026-12-22 03:00:00');

    $response = $this->withToken($this->token)->getJson('/api/bridging/v1/savings/transactions?limit=1')
        ->assertOk()
        ->assertJsonPath('meta.server_time', '2026-12-22T02:55:00Z')
        ->assertJsonPath('data.0', [
            'id' => $first->id,
            'number' => null,
            'member_id' => $budi->id,
            'member_number' => 'SPR-0001',
            'usipa_customer_id' => $budi->usipa_customer_id,
            'kind' => 'wajib',
            'type' => 'opening_balance',
            'amount' => 300000,
            'balance_after' => 300000,
            'reversed_transaction_id' => null,
            'description' => 'Uji bridging',
            'created_at' => '2026-12-01T03:00:00Z',
        ]);
    expect($response->json('meta.has_more'))->toBeTrue();

    // Koreksi dicatat sesudah halaman pertama; tetap terambil di halaman terakhir.
    $reversal = null;
    $pages = syncBridging($this->token, 'savings/transactions', ['limit' => 2], afterPage: function (int $page) use (&$reversal, $deposit, $budi) {
        if ($page === 1) {
            $reversal = savingsEntry($budi, SavingKind::Sukarela, SavingsTransactionType::Reversal, -50000, '2026-12-22 03:10:00', $deposit);
        }
    });
    expect(array_merge(...$pages))->toBe(SavingsTransaction::query()->orderBy('created_at')->orderBy('id')->pluck('id')->all())
        ->and(array_merge(...$pages))->toContain($reversal->id);

    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/transactions?updated_since=2026-12-22T02:55:00Z')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.type', 'reversal')
        ->assertJsonPath('data.0.amount', -50000)
        ->assertJsonPath('data.0.reversed_transaction_id', $deposit->id);
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/transactions?member_number=SPR-0002')
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.member_number', 'SPR-0002');
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/transactions?kind=sukarela')->assertJsonCount(2, 'data');
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/transactions?cursor=rusak')
        ->assertUnprocessable()->assertJsonValidationErrors('cursor');
});

it('mensyaratkan cakupan savings dan mencatat jumlah baris di log akses', function () {
    Member::factory()->count(3)->create();
    $membersOnly = integrationToken(integrationClient(name: 'Hanya anggota'));

    $this->withToken($membersOnly)->getJson('/api/bridging/v1/savings/balances')->assertForbidden()->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
    $this->withToken($membersOnly)->getJson('/api/bridging/v1/savings/transactions')->assertForbidden()->assertJsonPath('code', 'INTEGRATION_SCOPE_MISSING');
    $this->withToken($this->token)->getJson('/api/bridging/v1/savings/balances?limit=2')->assertOk();
    $this->withToken($this->token)->getJson('/api/bridging/v1/members')->assertForbidden();

    expect(IntegrationAccessLog::query()->orderBy('id')->pluck('rows')->all())->toBe([null, null, 2, null]);
});

it('seeder sandbox mengisi simpanan yang konsisten dengan ledger', function () {
    $this->travelTo('2026-12-22 03:00:00');
    $this->seed(BridgingSandboxSeeder::class);

    expect(now()->toDateTimeString())->toBe('2026-12-22 03:00:00')
        ->and(SavingsTransaction::query()->where('type', 'opening_balance')->count())->toBe(40 + 14)
        ->and(SavingsTransaction::query()->where('type', 'reversal')->count())->toBe(1);
    $this->artisan('savings-loan:check')->assertSuccessful();

    $total = fn (?string $asOf) => collect(syncBridging($this->token, 'savings/balances', ['limit' => 500, ...($asOf === null ? [] : ['as_of' => $asOf])], 'total'))->flatten()->sum();
    expect($total('2026-12-01'))->toBeLessThan($total(null))
        ->and($total('2026-11-01'))->toBe(0);
});
