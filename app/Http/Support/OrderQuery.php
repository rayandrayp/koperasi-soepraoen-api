<?php

namespace App\Http\Support;

use App\Enums\OrderStatus;
use App\Models\Order;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Filter daftar pesanan dan relasi detail, dipakai endpoint anggota dan staf.
 */
final class OrderQuery
{
    /**
     * @param  Builder<Order>  $query
     * @return LengthAwarePaginator<int, Order>
     */
    public static function paginate(Builder $query, FormRequest $request, bool $search): LengthAwarePaginator
    {
        return self::filter($query, $request, $search)->paginate(ListQuery::perPage($request));
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public static function filter(Builder $query, FormRequest $request, bool $search): Builder
    {
        $term = $search ? $request->string('q')->trim()->value() : '';

        $query
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('number', 'like', addcslashes($term, '%_\\').'%')
                ->orWhereHas('member', fn (Builder $m) => $m->where('member_number', $term)->orWhere('name', 'like', '%'.addcslashes($term, '%_\\').'%'))))
            ->when($request->filled('status'), fn (Builder $q) => self::whereStatus($q, OrderStatus::from($request->string('status')->value())))
            ->when($request->filled('payment_method'), fn (Builder $q) => $q->where('payment_method', $request->string('payment_method')->value()))
            ->when($request->has('active'), fn (Builder $q) => self::whereActive($q, $request->boolean('active')))
            ->when($search && $request->filled('member_id'), fn (Builder $q) => $q->where('member_id', $request->integer('member_id')))
            ->when($request->filled('from'), fn (Builder $q) => $q->where('created_at', '>=', LocalDate::startOfDayUtc($request->string('from')->value())))
            ->when($request->filled('to'), fn (Builder $q) => $q->where('created_at', '<=', LocalDate::endOfDayUtc($request->string('to')->value())));

        return ListQuery::sort($query, $request, '-created_at');
    }

    public static function loadDetail(Order $order): Order
    {
        return $order->load(['member', 'items', 'payment', 'sale', 'histories.user']);
    }

    /**
     * Status efektif: `pending_payment` yang lewat batas dihitung `expired` meski belum ditandai cron.
     *
     * @param  Builder<Order>  $query
     */
    private static function whereStatus(Builder $query, OrderStatus $status): void
    {
        match ($status) {
            OrderStatus::PendingPayment => $query->where('status', $status->value)
                ->where(fn (Builder $q) => $q->whereNull('reservation_expires_at')->orWhere('reservation_expires_at', '>', now())),
            OrderStatus::Expired => $query->where(fn (Builder $q) => $q->where('status', $status->value)
                ->orWhere(fn (Builder $q) => $q->where('status', OrderStatus::PendingPayment->value)->where('reservation_expires_at', '<=', now()))),
            default => $query->where('status', $status->value),
        };
    }

    /**
     * Berjalan = belum final; `pending_payment` yang lewat batas dihitung final (`expired`).
     *
     * @param  Builder<Order>  $query
     */
    private static function whereActive(Builder $query, bool $active): void
    {
        $running = [OrderStatus::Paid->value, OrderStatus::Preparing->value, OrderStatus::ReadyForPickup->value];

        $query->where(function (Builder $q) use ($active, $running) {
            if ($active) {
                $q->whereIn('status', $running)->orWhere(fn (Builder $q) => self::whereStatus($q, OrderStatus::PendingPayment));
            } else {
                $q->whereIn('status', [OrderStatus::Completed->value, OrderStatus::Cancelled->value])->orWhere(fn (Builder $q) => self::whereStatus($q, OrderStatus::Expired));
            }
        });
    }
}
