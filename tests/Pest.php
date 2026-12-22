<?php

use App\Enums\BridgingScope;
use App\Enums\Role;
use App\Enums\SavingKind;
use App\Enums\SavingsTransactionType;
use App\Enums\StockMovementType;
use App\Enums\WalletTransactionType;
use App\Models\CashShift;
use App\Models\IntegrationClient;
use App\Models\Member;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Services\CashShiftService;
use App\Services\IntegrationClientService;
use App\Services\SavingsLedger;
use App\Services\StockLedger;
use App\Services\WalletLedger;
use App\Services\WalletPinService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Test konkurensi menjalankan proses PHP terpisah, sehingga datanya harus benar-benar di-commit.
pest()->extend(TestCase::class)
    ->use(DatabaseMigrations::class)
    ->in('Concurrency');

/**
 * @param  array<string, mixed>  $attributes
 */
function userWithRole(Role $role, array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->assignRole($role->value);

    return $user;
}

/**
 * Produk aktif dengan stok awal lewat ledger.
 *
 * @param  array<string, mixed>  $attributes
 */
function productWithStock(int $stock, array $attributes = []): Product
{
    $product = Product::factory()->create($attributes);

    if ($stock > 0) {
        DB::transaction(fn () => app(StockLedger::class)->record($product, StockMovementType::OpeningStock, $stock));
    }

    return $product->refresh();
}

function openShiftFor(User $user, int $openingCash = 100000): CashShift
{
    return app(CashShiftService::class)->open($user, $openingCash);
}

/**
 * Payload penjualan tunai. $lines: [[Product, qty], ...].
 *
 * @param  list<array{0: Product, 1: int}>  $lines
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function cashSalePayload(array $lines, int $amount, ?int $cashReceived = null, array $overrides = []): array
{
    return [
        'items' => array_map(fn (array $line) => ['product_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
        'payments' => [['method' => 'cash', 'amount' => $amount, 'cash_received' => $cashReceived ?? $amount]],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $payload
 */
function postSale(array $payload, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson('/api/v1/sales', $payload);
}

/**
 * @param  array<string, mixed>  $payload
 */
function reverseSale(Sale $sale, string $type, array $payload, ?string $key = null): TestResponse
{
    return test()->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())->postJson("/api/v1/sales/{$sale->id}/{$type}", $payload);
}

/**
 * Anggota aktif dengan saldo (lewat ledger) dan PIN saldo.
 *
 * @param  array<string, mixed>  $attributes
 */
function memberWithBalance(int $balance, ?string $pin = '135790', array $attributes = []): Member
{
    $member = Member::factory()->create($attributes);

    if ($balance > 0) {
        DB::transaction(fn () => app(WalletLedger::class)->record($member->wallet, WalletTransactionType::Adjustment, $balance, null, 'Saldo uji'));
    }

    if ($pin !== null) {
        app(WalletPinService::class)->change($member->wallet->refresh(), $pin, null);
    }

    return $member->refresh()->load(['wallet', 'user']);
}

/**
 * Isi unduhan CSV (UTF-8 dengan BOM) sebagai baris-baris sel.
 *
 * @return list<list<string>>
 */
function csvRows(TestResponse $response): array
{
    $body = $response->streamedContent();
    expect(str_starts_with($body, "\u{FEFF}"))->toBeTrue();

    $lines = preg_split('/\r?\n/', trim(substr($body, 3))) ?: [];

    return array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), $lines);
}

/**
 * Anggota aktif dengan simpanan sukarela (lewat ledger simpanan) dan PIN saldo.
 *
 * @param  array<string, mixed>  $attributes
 */
function memberWithSavings(int $sukarela, array $attributes = []): Member
{
    $member = memberWithBalance(0, null, $attributes);

    if ($sukarela > 0) {
        DB::transaction(fn () => app(SavingsLedger::class)->record($member->savingsAccount, SavingKind::Sukarela, SavingsTransactionType::Deposit, $sukarela, null, 'Simpanan uji'));
    }

    return $member->refresh()->load(['savingsAccount', 'user']);
}

/**
 * Dokumen OpenAPI hasil ekspor dari kode saat ini (sekali per proses test).
 *
 * @return array<string, mixed>
 */
function exportedOpenApi(): array
{
    static $doc = null;

    if ($doc === null) {
        $path = storage_path('framework/testing/openapi-uji.json');
        File::ensureDirectoryExists(dirname($path));
        test()->artisan('scramble:export', ['--path' => $path])->assertSuccessful();
        $doc = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        File::delete($path);
    }

    return $doc;
}

/**
 * Klien integrasi API bridging dengan IP yang diizinkan.
 *
 * @param  list<string>  $ips
 */
function integrationClient(array $ips = ['127.0.0.1'], string $name = 'PUSKOPAD Sandbox'): IntegrationClient
{
    return app(IntegrationClientService::class)->create($name, $ips, null, null);
}

/**
 * @param  list<BridgingScope>  $scopes
 */
function integrationToken(IntegrationClient $client, array $scopes = [BridgingScope::Members], ?int $days = null): string
{
    return app(IntegrationClientService::class)->issueToken($client, 'uji', $scopes, $days)->plainTextToken;
}
