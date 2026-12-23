<?php

use App\Http\Controllers\Bridging\DeductionController;
use App\Http\Controllers\Bridging\LoanController;
use App\Http\Controllers\Bridging\MasterDataController;
use App\Http\Controllers\Bridging\MemberController;
use App\Http\Controllers\Bridging\PingController;
use App\Http\Controllers\Bridging\SavingsController;
use App\Http\Controllers\Bridging\StoreController;
use App\Http\Controllers\Bridging\StoreCreditController;
use Illuminate\Support\Facades\Route;

/*
| API bridging baca-saja untuk PUSKOPAD (`/api/bridging/v1`, docs/RENCANA-BRIDGING.md). Middleware grup
| `bridging` (bootstrap/app.php): log akses, saklar, token klien, batas IP, throttle. Endpoint data memakai
| `bridging.scope:<cakupan>`.
*/

Route::get('/ping', PingController::class)->name('ping');

Route::middleware('bridging.scope:members')->group(function () {
    Route::get('/members', [MemberController::class, 'index'])->name('members.index');
    Route::get('/members/{member_number}', [MemberController::class, 'show'])->name('members.show');
    Route::get('/master/ranks', [MasterDataController::class, 'ranks'])->name('master.ranks');
    Route::get('/master/satkers', [MasterDataController::class, 'satkers'])->name('master.satkers');
});

Route::middleware('bridging.scope:savings')->group(function () {
    Route::get('/savings/balances', [SavingsController::class, 'balances'])->name('savings.balances');
    Route::get('/savings/transactions', [SavingsController::class, 'transactions'])->name('savings.transactions');
});

Route::middleware('bridging.scope:loans')->group(function () {
    Route::get('/loans', [LoanController::class, 'index'])->name('loans.index');
    Route::get('/loans/{number}/installments', [LoanController::class, 'installments'])->name('loans.installments');
    Route::get('/loan-installments', [LoanController::class, 'allInstallments'])->name('loan-installments.index');
    Route::get('/loan-payments', [LoanController::class, 'payments'])->name('loan-payments.index');
});

Route::middleware('bridging.scope:deductions')->group(function () {
    Route::get('/deductions', [DeductionController::class, 'index'])->name('deductions.index');
});

Route::middleware('bridging.scope:store')->prefix('store')->name('store.')->group(function () {
    Route::get('/monthly', [StoreController::class, 'monthly'])->name('monthly');
    Route::get('/member-purchases', [StoreController::class, 'memberPurchases'])->name('member-purchases');
    Route::get('/products-sold', [StoreController::class, 'productsSold'])->name('products-sold');
    Route::get('/purchases', [StoreController::class, 'purchases'])->name('purchases');
    Route::get('/stocktakes', [StoreController::class, 'stocktakes'])->name('stocktakes');
    Route::get('/stock', [StoreController::class, 'stock'])->name('stock');
    Route::get('/sales', [StoreController::class, 'sales'])->name('sales');
    Route::get('/credits', [StoreCreditController::class, 'index'])->name('credits.index');
    Route::get('/credits/{number}/installments', [StoreCreditController::class, 'installments'])->name('credits.installments');
    Route::get('/credit-installments', [StoreCreditController::class, 'allInstallments'])->name('credit-installments.index');
    Route::get('/credit-payments', [StoreCreditController::class, 'payments'])->name('credit-payments.index');
    Route::get('/credit-limits', [StoreCreditController::class, 'limits'])->name('credit-limits');
});
