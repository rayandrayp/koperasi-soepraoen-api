<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CashShift;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Services\CashShiftService;

beforeEach(function () {
    $this->travelTo('2026-12-10 03:00:00');
    $this->admin = userWithRole(Role::Admin, ['username' => 'pengurus']);
    $this->kasir = userWithRole(Role::Kasir);
    $this->kasirLain = userWithRole(Role::Kasir);
    $this->gula = productWithStock(20, ['selling_price' => 16000]);
    $this->kopi = productWithStock(10, ['selling_price' => 2500]);

    $this->shift = openShiftFor($this->kasir, 50000);
    $this->actingAs($this->kasir);
    $this->sale = Sale::findOrFail(postSale(cashSalePayload([[$this->gula, 2], [$this->kopi, 4]], 42000, 50000))->json('data.id'));
    $this->supervisor = ['username' => 'pengurus', 'password' => 'password'];
});

function closeShift(CashShift $shift, int $counted): void
{
    app(CashShiftService::class)->close($shift, $counted, null, $shift->user);
}

it('void mengembalikan stok, mengeluarkan tunai dari shift penjualan, dan mencatat audit', function () {
    reverseSale($this->sale, 'void', ['reason' => 'Salah input barang', 'supervisor' => $this->supervisor])
        ->assertOk()
        ->assertJsonPath('data.status', 'voided')
        ->assertJsonPath('data.reversal.cash_shift_id', $this->shift->id)
        ->assertJsonPath('data.reversal.requested_by.id', $this->kasir->id);

    expect($this->gula->fresh()?->stock_on_hand)->toBe(20)
        ->and($this->kopi->fresh()?->stock_on_hand)->toBe(10)
        ->and(StockMovement::query()->where('type', 'sale_return_in')->where('reference_type', 'sale_reversal')->count())->toBe(2)
        ->and(app(CashShiftService::class)->summarize($this->shift)['expected_cash'])->toBe(50000);

    $log = AuditLog::query()->where('action', 'sale.voided')->sole();
    expect($log->auditable_id)->toBe($this->sale->id)
        ->and($log->user_id)->toBe($this->kasir->id)
        ->and($log->new_values)->toMatchArray([
            'number' => $this->sale->number,
            'total' => 42000,
            'cash_refunded' => 42000,
            'reason' => 'Salah input barang',
            'authorized_by' => $this->admin->id,
        ]);

    $this->artisan('stock:check')->assertSuccessful();
});

it('mengembalikan hasil yang sama untuk void yang dikirim ulang dan menolak pembalikan kedua', function () {
    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => $this->supervisor], 'void-kunci-1')->assertOk();

    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => $this->supervisor], 'void-kunci-1')
        ->assertOk()
        ->assertHeader('Idempotent-Replayed', 'true');

    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => $this->supervisor])
        ->assertConflict()
        ->assertJsonPath('code', 'SALE_ALREADY_REVERSED');

    expect($this->gula->fresh()?->stock_on_hand)->toBe(20);
});

it('butuh alasan dan otorisasi admin untuk void', function () {
    reverseSale($this->sale, 'void', ['supervisor' => $this->supervisor])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reason']);

    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal'])
        ->assertForbidden()
        ->assertJsonPath('code', 'SUPERVISOR_AUTH_FAILED');

    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => ['username' => 'pengurus', 'password' => 'keliru']])
        ->assertForbidden()
        ->assertJsonPath('code', 'SUPERVISOR_AUTH_FAILED');

    expect($this->sale->fresh()?->status->value)->toBe('completed');
});

it('kasir tidak bisa me-void penjualan kasir lain, admin bisa', function () {
    $this->actingAs($this->kasirLain);
    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => $this->supervisor])->assertForbidden();

    $this->actingAs($this->admin);
    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal'])
        ->assertOk()
        ->assertJsonPath('data.reversal.authorized_by.id', $this->admin->id)
        ->assertJsonPath('data.reversal.cash_shift_id', $this->shift->id);
});

it('menolak void setelah shift penjualan ditutup; retur memakai shift pemroses', function () {
    closeShift($this->shift, 92000);

    reverseSale($this->sale, 'void', ['reason' => 'Pembeli batal', 'supervisor' => $this->supervisor])
        ->assertConflict()
        ->assertJsonPath('code', 'VOID_NOT_ALLOWED');

    // Retur butuh shift terbuka milik pemroses.
    reverseSale($this->sale, 'return', ['reason' => 'Barang rusak', 'supervisor' => $this->supervisor])
        ->assertConflict()
        ->assertJsonPath('code', 'SHIFT_NOT_OPEN');

    $this->travel(2)->days();
    $shiftLain = openShiftFor($this->kasirLain, 100000);
    $this->actingAs($this->kasirLain);

    reverseSale($this->sale, 'return', ['reason' => 'Barang rusak', 'supervisor' => $this->supervisor])
        ->assertOk()
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.reversal.type', 'return')
        ->assertJsonPath('data.reversal.cash_shift_id', $shiftLain->id)
        ->assertJsonPath('data.reversal.cash_refunded', 42000);

    $summary = app(CashShiftService::class)->summarize($shiftLain);
    expect($summary['returns_count'])->toBe(1)
        ->and($summary['returns_cash_refunded'])->toBe(42000)
        ->and($summary['expected_cash'])->toBe(58000)
        ->and($this->shift->fresh()?->expected_cash)->toBe(92000)
        ->and($this->gula->fresh()?->stock_on_hand)->toBe(20)
        ->and(AuditLog::query()->where('action', 'sale.returned')->count())->toBe(1);

    reverseSale($this->sale, 'return', ['reason' => 'Barang rusak', 'supervisor' => $this->supervisor])
        ->assertConflict()
        ->assertJsonPath('code', 'SALE_ALREADY_REVERSED');
});

it('menolak retur di luar batas hari', function () {
    closeShift($this->shift, 92000);
    $this->travel(8)->days();
    openShiftFor($this->kasir);

    reverseSale($this->sale, 'return', ['reason' => 'Barang rusak', 'supervisor' => $this->supervisor])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'RETURN_PERIOD_EXPIRED');

    expect($this->sale->fresh()?->status->value)->toBe('completed');
});

it('menolak penjualan dan pembalikan masuk ke shift yang sudah ditutup', function () {
    closeShift($this->shift, 92000);

    postSale(cashSalePayload([[$this->gula, 1]], 16000))
        ->assertConflict()
        ->assertJsonPath('code', 'SHIFT_NOT_OPEN');

    expect(fn () => $this->shift->fresh()?->update(['counted_cash' => 1]))->toThrow(LogicException::class);
});
