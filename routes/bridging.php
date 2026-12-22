<?php

use App\Http\Controllers\Bridging\MasterDataController;
use App\Http\Controllers\Bridging\MemberController;
use App\Http\Controllers\Bridging\PingController;
use App\Http\Controllers\Bridging\SavingsController;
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
