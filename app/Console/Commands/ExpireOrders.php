<?php

namespace App\Console\Commands;

use App\Services\OrderService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:expire')]
#[Description('Menandai pesanan online yang lewat batas bayar sebagai expired dan membatalkan QRIS-nya.')]
class ExpireOrders extends Command
{
    public function handle(OrderService $orders): int
    {
        $count = $orders->expireDue();
        $this->info("{$count} pesanan ditandai kedaluwarsa.");

        return self::SUCCESS;
    }
}
