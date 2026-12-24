<?php

use App\Enums\ErrorCode;
use App\Enums\Role;
use App\Exceptions\BusinessException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/v1/_uji')->group(function () {
        Route::get('/bisnis', fn () => throw new BusinessException(ErrorCode::StockInsufficient, 'Stok tidak cukup.', 409));
        Route::get('/rusak', fn () => throw new RuntimeException('rahasia internal'));
        Route::get('/khusus-admin', fn () => ['ok' => true])->middleware(['auth:sanctum', 'role:admin']);
    });
});

it('memakai format seragam untuk BusinessException', function () {
    $this->getJson('/api/v1/_uji/bisnis')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Stok tidak cukup.', 'code' => 'STOCK_INSUFFICIENT']);
});

it('mencatat BusinessException di log hanya bila berstatus 5xx', function () {
    $handler = app(ExceptionHandler::class);

    expect($handler->shouldReport(new BusinessException(ErrorCode::StockInsufficient, 'Stok tidak cukup.', 409)))->toBeFalse()
        ->and($handler->shouldReport(new BusinessException(ErrorCode::PaymentGatewayError, 'Gateway tidak menjawab.', 502)))->toBeTrue()
        ->and($handler->shouldReport(new RuntimeException('rusak')))->toBeTrue();
});

it('menyembunyikan detail error server bila debug mati', function () {
    config(['app.debug' => false]);

    $this->getJson('/api/v1/_uji/rusak')
        ->assertStatus(500)
        ->assertExactJson(['message' => 'Terjadi kesalahan pada server.', 'code' => 'SERVER_ERROR']);
});

it('mengembalikan NOT_FOUND untuk alamat yang tidak ada', function () {
    $this->getJson('/api/v1/tidak-ada')
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('mengembalikan METHOD_NOT_ALLOWED untuk metode yang salah', function () {
    $this->getJson('/api/v1/auth/login')
        ->assertMethodNotAllowed()
        ->assertJsonPath('code', 'METHOD_NOT_ALLOWED');
});

it('menolak peran yang tidak berhak dengan FORBIDDEN', function () {
    $this->actingAs(userWithRole(Role::Kasir))
        ->getJson('/api/v1/_uji/khusus-admin')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('mengizinkan peran yang berhak', function () {
    $this->actingAs(userWithRole(Role::Admin))
        ->getJson('/api/v1/_uji/khusus-admin')
        ->assertOk();
});
