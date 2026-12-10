<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\ProductBarcodeController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductPhotoController;
use App\Http\Controllers\ProductStockController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\StocktakeController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\WorkUnitController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('auth.login');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::post('/auth/change-password', [AuthController::class, 'changePassword'])
        ->middleware('throttle:login')
        ->name('auth.change-password');
    Route::get('/me', [AuthController::class, 'me'])->name('me');

    Route::middleware('password.changed')->group(function () {
        Route::apiResource('work-units', WorkUnitController::class)->only(['index', 'store', 'update']);
        Route::apiResource('categories', CategoryController::class)->only(['index', 'store', 'update']);
        Route::apiResource('units', UnitController::class)->only(['index', 'store', 'update']);

        Route::apiResource('members', MemberController::class)->only(['index', 'store', 'show', 'update']);
        Route::post('/members/{member}/activate', [MemberController::class, 'activate'])->name('members.activate');
        Route::post('/members/{member}/deactivate', [MemberController::class, 'deactivate'])->name('members.deactivate');
        Route::post('/members/{member}/reset-password', [MemberController::class, 'resetPassword'])->name('members.reset-password');

        Route::get('/products/lookup', [ProductController::class, 'lookup'])->name('products.lookup');
        Route::apiResource('products', ProductController::class)->only(['index', 'store', 'show', 'update']);
        Route::post('/products/{product}/barcodes', [ProductBarcodeController::class, 'store'])->name('products.barcodes.store');
        Route::delete('/products/{product}/barcodes/{barcode}', [ProductBarcodeController::class, 'destroy'])->name('products.barcodes.destroy');
        Route::post('/products/{product}/photo', [ProductPhotoController::class, 'store'])->name('products.photo.store');
        Route::delete('/products/{product}/photo', [ProductPhotoController::class, 'destroy'])->name('products.photo.destroy');

        Route::get('/products/{product}/stock-movements', [ProductStockController::class, 'movements'])->name('products.stock-movements');
        Route::post('/products/{product}/stock-adjustments', [ProductStockController::class, 'adjust'])->name('products.stock-adjustments');

        Route::apiResource('suppliers', SupplierController::class)->only(['index', 'store', 'update']);

        Route::apiResource('purchases', PurchaseController::class)->only(['index', 'store', 'show']);
        Route::post('/purchases/{purchase}/void', [PurchaseController::class, 'void'])->name('purchases.void');

        Route::apiResource('stocktakes', StocktakeController::class)->only(['index', 'store', 'show']);
        Route::get('/stocktakes/{stocktake}/items', [StocktakeController::class, 'items'])->name('stocktakes.items');
        Route::put('/stocktakes/{stocktake}/items', [StocktakeController::class, 'count'])->name('stocktakes.count');
        Route::post('/stocktakes/{stocktake}/confirm', [StocktakeController::class, 'confirm'])->name('stocktakes.confirm');
        Route::post('/stocktakes/{stocktake}/cancel', [StocktakeController::class, 'cancel'])->name('stocktakes.cancel');

        Route::get('/imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('/imports/products', [ImportController::class, 'storeProducts'])->name('imports.products.store');
        Route::post('/imports/members', [ImportController::class, 'storeMembers'])->name('imports.members.store');
        Route::get('/imports/{import}', [ImportController::class, 'show'])->name('imports.show');
        Route::get('/imports/{import}/rows', [ImportController::class, 'rows'])->name('imports.rows');
        Route::get('/imports/{import}/invalid-rows.csv', [ImportController::class, 'invalidRows'])->name('imports.invalid-rows');
        Route::post('/imports/{import}/commit', [ImportController::class, 'commit'])->name('imports.commit');
        Route::post('/imports/{import}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel');
    });
});
