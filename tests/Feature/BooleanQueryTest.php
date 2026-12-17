<?php

use App\Enums\Role;
use App\Http\Requests\Catalog\ListCatalogRequest;
use App\Http\Requests\Import\ListImportRowsRequest;
use App\Http\Requests\MasterData\ListMasterDataRequest;
use App\Http\Requests\Order\ListOrdersRequest;
use App\Http\Requests\Product\ListProductsRequest;
use App\Http\Requests\Report\StockReportRequest;
use App\Http\Requests\SalaryTopup\ListSalaryTopupItemsRequest;
use App\Http\Requests\SavingsLoan\ListLoansRequest;
use App\Http\Requests\SavingsLoanPosting\ListSavingsLoanPostingItemsRequest;
use App\Http\Requests\Stocktake\ListStocktakeItemsRequest;
use App\Http\Requests\User\ListUsersRequest;
use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * AR-14: parameter query boolean menerima `true`/`false` (serialisasi OpenAPI) selain `1`/`0`.
 *
 * @param  class-string<FormRequest>  $class
 * @param  array<string, string>  $query
 */
function validateListQuery(string $class, array $query): FormRequest
{
    $request = $class::create('/', 'GET', $query);
    $request->setContainer(app())->setRedirector(app('redirect'));
    $request->validateResolved();

    return $request;
}

/** Semua parameter query boolean di kontrak (21 parameter di 21 endpoint, lewat 11 FormRequest). */
dataset('boolean query params', [
    'katalog' => [ListCatalogRequest::class, ['in_stock']],
    'baris impor' => [ListImportRowsRequest::class, ['is_valid']],
    'data master' => [ListMasterDataRequest::class, ['is_active']],
    'pesanan' => [ListOrdersRequest::class, ['active']],
    'produk' => [ListProductsRequest::class, ['is_active', 'is_online', 'is_favorite', 'low_stock']],
    'laporan stok' => [StockReportRequest::class, ['is_active', 'low_stock']],
    'rincian top-up' => [ListSalaryTopupItemsRequest::class, ['is_valid', 'has_warnings']],
    'pinjaman' => [ListLoansRequest::class, ['overdue']],
    'rincian posting' => [ListSavingsLoanPostingItemsRequest::class, ['has_installments']],
    'rincian opname' => [ListStocktakeItemsRequest::class, ['has_difference']],
    'akun' => [ListUsersRequest::class, ['is_active']],
]);

it('menerima true/false, TRUE/False, dan 1/0 untuk parameter boolean', function (string $class, array $fields) {
    foreach (['true' => true, 'TRUE' => true, 'false' => false, 'False' => false, '1' => true, '0' => false] as $raw => $expected) {
        $request = validateListQuery($class, array_fill_keys($fields, $raw));

        foreach ($fields as $field) {
            expect($request->boolean($field))->toBe($expected, "{$class}?{$field}={$raw}");
        }
    }
})->with('boolean query params');

it('tetap menolak nilai boolean lain', function (string $class, array $fields) {
    foreach (['yes', 'on', '2'] as $raw) {
        expect(fn () => validateListQuery($class, [$fields[0] => $raw]))
            ->toThrow(ValidationException::class);
    }
})->with('boolean query params');

it('memfilter dengan ?param=true dan ?param=false lewat HTTP', function () {
    $this->actingAs(userWithRole(Role::Admin));
    $aktif = Product::factory()->create(['is_active' => true]);
    $nonaktif = Product::factory()->create(['is_active' => false]);

    $this->getJson('/api/v1/products?is_active=true')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $aktif->id);
    $this->getJson('/api/v1/products?is_active=false')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $nonaktif->id);
    $this->getJson('/api/v1/categories?is_active=true')->assertOk();
    $this->getJson('/api/v1/orders?active=false')->assertOk();
    $this->getJson('/api/v1/products?is_active=yes')->assertUnprocessable();
});

it('memuat pesanan anggota dengan ?active=true', function () {
    $this->actingAs(memberWithBalance(0)->user);

    $this->getJson('/api/v1/me/orders?active=true')->assertOk();
    $this->getJson('/api/v1/me/loans?overdue=false')->assertOk();
});
