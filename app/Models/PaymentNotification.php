<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Notifikasi (webhook) dari gateway, disimpan apa adanya sebagai jejak.
 *
 * @property int $id
 * @property string $provider
 * @property string|null $order_id
 * @property int|null $payment_id
 * @property bool $signature_valid
 * @property string|null $transaction_status
 * @property string $result
 * @property array<string, mixed> $payload
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class PaymentNotification extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Notifikasi gateway tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Notifikasi gateway tidak boleh dihapus.'));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'signature_valid' => 'boolean',
            'payload' => 'array',
        ];
    }
}
