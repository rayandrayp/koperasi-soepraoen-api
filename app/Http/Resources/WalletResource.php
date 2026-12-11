<?php

namespace App\Http\Resources;

use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Wallet
 */
class WalletResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'member' => [
                'id' => $this->member->id,
                'member_number' => $this->member->member_number,
                'name' => $this->member->name,
                'status' => $this->member->status,
            ],
            /** Saldo dalam rupiah. Hanya untuk belanja; tidak dapat ditarik tunai. */
            'balance' => $this->balance,
            'pin' => [
                'is_set' => $this->pin_hash !== null,
                'is_locked' => $this->isPinLocked(),
                'locked_until' => $this->isPinLocked() ? $this->locked_until?->toIso8601String() : null,
            ],
        ];
    }
}
