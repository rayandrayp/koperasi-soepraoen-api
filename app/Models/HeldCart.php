<?php

namespace App\Models;

use App\Enums\DiscountType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Keranjang tertahan. Hanya menyimpan produk, jumlah, dan diskon; harga dihitung ulang saat dilanjutkan.
 *
 * @property int $id
 * @property int $user_id
 * @property int $cash_shift_id
 * @property string|null $label
 * @property list<array{product_id: int, quantity: int}> $items
 * @property DiscountType|null $discount_type
 * @property int|null $discount_value
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read User $user
 */
class HeldCart extends Model
{
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'items' => 'array',
            'discount_type' => DiscountType::class,
            'discount_value' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
