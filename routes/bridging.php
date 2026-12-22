<?php

use App\Http\Controllers\Bridging\PingController;
use Illuminate\Support\Facades\Route;

/*
| API bridging baca-saja untuk PUSKOPAD (`/api/bridging/v1`, docs/RENCANA-BRIDGING.md). Middleware grup
| `bridging` (bootstrap/app.php): log akses, saklar, token klien, batas IP, throttle. Endpoint data memakai
| `bridging.scope:<cakupan>`.
*/

Route::get('/ping', PingController::class)->name('ping');
