<?php

use App\Enums\Role;
use App\Models\HeldCart;

beforeEach(function () {
    $this->kasir = userWithRole(Role::Kasir);
    $this->gula = productWithStock(20, ['selling_price' => 16000]);
    $this->actingAs($this->kasir);
});

it('menahan, mengubah, menampilkan dengan harga terkini, dan menghapus keranjang', function () {
    openShiftFor($this->kasir);

    $id = $this->postJson('/api/v1/held-carts', [
        'label' => 'Bu Sri',
        'items' => [['product_id' => $this->gula->id, 'quantity' => 2]],
        'discount' => ['type' => 'amount', 'value' => 500],
    ])->assertCreated()
        ->assertJsonPath('data.label', 'Bu Sri')
        ->assertJsonPath('data.discount.value', 500)
        ->json('data.id');

    $this->putJson("/api/v1/held-carts/{$id}", ['items' => [['product_id' => $this->gula->id, 'quantity' => 3]]])
        ->assertOk()
        ->assertJsonPath('data.items.0.quantity', 3)
        ->assertJsonPath('data.discount', null);

    $this->gula->update(['selling_price' => 17000]);

    $this->getJson('/api/v1/held-carts')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.items.0.product.selling_price', 17000);

    $this->deleteJson("/api/v1/held-carts/{$id}")->assertNoContent();
    expect(HeldCart::query()->count())->toBe(0);
});

it('butuh shift terbuka dan membatasi jumlah keranjang', function () {
    $cart = ['items' => [['product_id' => $this->gula->id, 'quantity' => 1]]];

    $this->postJson('/api/v1/held-carts', $cart)->assertConflict()->assertJsonPath('code', 'SHIFT_NOT_OPEN');

    openShiftFor($this->kasir);
    foreach (range(1, 10) as $ignored) {
        $this->postJson('/api/v1/held-carts', $cart)->assertCreated();
    }

    $this->postJson('/api/v1/held-carts', $cart)->assertUnprocessable()->assertJsonValidationErrors(['items']);
});

it('keranjang kasir lain tidak terlihat dan tidak bisa diubah', function () {
    openShiftFor($this->kasir);
    $id = $this->postJson('/api/v1/held-carts', ['items' => [['product_id' => $this->gula->id, 'quantity' => 1]]])->json('data.id');

    $this->actingAs(userWithRole(Role::Kasir));
    $this->getJson('/api/v1/held-carts')->assertJsonCount(0, 'data');
    $this->putJson("/api/v1/held-carts/{$id}", ['items' => [['product_id' => $this->gula->id, 'quantity' => 5]]])->assertForbidden();
    $this->deleteJson("/api/v1/held-carts/{$id}")->assertForbidden();
});
