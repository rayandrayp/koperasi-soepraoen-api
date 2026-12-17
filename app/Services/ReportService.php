<?php

namespace App\Services;

use App\Enums\MemberStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Http\Support\ReportRange;
use App\Models\Member;
use App\Models\Order;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Wallet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Angka laporan. Penjualan bersih = penjualan berstatus `completed` pada tanggal transaksinya (zona toko);
 * void/retur selalu seluruh transaksi sehingga dikeluarkan dari tanggal aslinya dan ditampilkan terpisah.
 * Laba kotor = total item (setelah diskon) − harga beli snapshot × qty.
 */
class ReportService
{
    /**
     * @return array<string, mixed>
     */
    public function sales(ReportRange $range): array
    {
        $completed = $this->completedSales($range);

        $totals = (clone $completed)
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(subtotal), 0) AS subtotal, COALESCE(SUM(discount_amount), 0) AS discount, COALESCE(SUM(total), 0) AS total')
            ->first();
        $cost = $this->cost($range)->selectRaw('COALESCE(SUM(sale_items.unit_cost * sale_items.quantity), 0) AS cost')->value('cost');

        $reversed = DB::table('sales')
            ->whereBetween('completed_at', [$range->startUtc(), $range->endUtc()])
            ->whereIn('status', [SaleStatus::Voided->value, SaleStatus::Returned->value])
            ->groupBy('status')
            ->selectRaw('status, COUNT(*) AS count, SUM(total) AS total')
            ->get()
            ->mapWithKeys(fn (object $row) => [(string) ((array) $row)['status'] => (array) $row]);

        $offset = [ReportRange::offsetMinutes()];
        $salesByDay = (clone $completed)->selectRaw('DATE(DATE_ADD(sales.completed_at, INTERVAL ? MINUTE)) AS day, COUNT(*) AS count, SUM(total) AS total', $offset)->groupBy('day')->get()->keyBy('day');
        $costByDay = $this->cost($range)->selectRaw('DATE(DATE_ADD(sales.completed_at, INTERVAL ? MINUTE)) AS day, SUM(sale_items.unit_cost * sale_items.quantity) AS cost', $offset)->groupBy('day')->pluck('cost', 'day');

        $byMethod = DB::table('sale_payments')
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()])
            ->groupBy('sale_payments.method')
            ->selectRaw('sale_payments.method AS method, COUNT(DISTINCT sales.id) AS count, SUM(sale_payments.amount) AS amount')
            ->get()
            ->keyBy('method');

        $byCashier = (clone $completed)
            ->join('users', 'users.id', '=', 'sales.cashier_id')
            ->where('sales.source', SaleSource::Kasir->value)
            ->groupBy('sales.cashier_id', 'users.name')
            ->orderBy('users.name')
            ->selectRaw('sales.cashier_id AS id, users.name AS name, COUNT(*) AS count, SUM(sales.total) AS total')
            ->get();

        $online = (clone $completed)->where('sales.source', SaleSource::Online->value)
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->first();

        $total = (int) $totals?->getAttribute('total');

        return [
            'range' => $range->toArray(),
            'summary' => [
                'transactions' => (int) $totals?->getAttribute('count'),
                'subtotal' => (int) $totals?->getAttribute('subtotal'),
                'discount' => (int) $totals?->getAttribute('discount'),
                'total' => $total,
                'cost' => (int) $cost,
                'gross_profit' => $total - (int) $cost,
                'voided' => ['count' => (int) ($reversed->get('voided')['count'] ?? 0), 'total' => (int) ($reversed->get('voided')['total'] ?? 0)],
                'returned' => ['count' => (int) ($reversed->get('returned')['count'] ?? 0), 'total' => (int) ($reversed->get('returned')['total'] ?? 0)],
            ],
            /** @var list<array{date: string, transactions: int, total: int, gross_profit: int}> */
            'by_day' => array_map(function (string $date) use ($salesByDay, $costByDay) {
                $row = $salesByDay->get($date);
                $total = (int) $row?->getAttribute('total');

                return [
                    'date' => $date,
                    'transactions' => (int) $row?->getAttribute('count'),
                    'total' => $total,
                    'gross_profit' => $total - (int) ($costByDay[$date] ?? 0),
                ];
            }, $range->dates()),
            /** @var list<array{method: 'cash'|'qris'|'wallet', transactions: int, amount: int}> */
            'by_payment_method' => array_map(fn (string $method) => [
                'method' => $method,
                'transactions' => (int) ($byMethod->get($method)->count ?? 0),
                'amount' => (int) ($byMethod->get($method)->amount ?? 0),
            ], ['cash', 'qris', 'wallet']),
            'by_channel' => [
                /** @var list<array{cashier: array{id: int, name: string}, transactions: int, total: int}> */
                'cashiers' => $byCashier->map(fn ($row) => [
                    'cashier' => ['id' => (int) $row->getAttribute('id'), 'name' => (string) $row->getAttribute('name')],
                    'transactions' => (int) $row->getAttribute('count'),
                    'total' => (int) $row->getAttribute('total'),
                ])->values()->all(),
                'online' => ['transactions' => (int) $online?->getAttribute('count'), 'total' => (int) $online?->getAttribute('total')],
            ],
        ];
    }

    /**
     * Produk terjual dalam rentang, urut qty terbanyak.
     */
    public function products(ReportRange $range): QueryBuilder
    {
        return DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()])
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id AS product_id, MAX(sale_items.sku) AS sku, MAX(sale_items.name) AS name, SUM(sale_items.quantity) AS quantity, SUM(sale_items.total) AS revenue, SUM(sale_items.unit_cost * sale_items.quantity) AS cost, COUNT(DISTINCT sales.id) AS transactions')
            ->orderByDesc('quantity')
            ->orderBy('sale_items.product_id');
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $today = ReportRange::lastDays(1);
        $todaySales = $this->completedSales($today)->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->first();
        $todayOnline = $this->completedSales($today)->where('source', SaleSource::Online->value)->count();

        $lowStock = Product::query()->where('is_active', true)->where('min_stock', '>', 0)->whereColumn('stock_on_hand', '<=', 'min_stock');

        return [
            'today' => [
                'transactions' => (int) $todaySales?->getAttribute('count'),
                'online_transactions' => $todayOnline,
                'total' => (int) $todaySales?->getAttribute('total'),
            ],
            'active_members' => Member::query()->where('status', MemberStatus::Active->value)->count(),
            'wallet_outstanding' => (int) Wallet::query()->sum('balance'),
            'low_stock' => [
                'count' => (clone $lowStock)->count(),
                /** @var list<array{id: int, sku: string, name: string, stock_on_hand: int, min_stock: int}> */
                'items' => (clone $lowStock)->orderByRaw('CAST(stock_on_hand AS SIGNED) - CAST(min_stock AS SIGNED)')->orderBy('id')->limit(5)
                    ->get(['id', 'sku', 'name', 'stock_on_hand', 'min_stock'])
                    ->map(fn (Product $p) => ['id' => $p->id, 'sku' => $p->sku, 'name' => $p->name, 'stock_on_hand' => $p->stock_on_hand, 'min_stock' => $p->min_stock])
                    ->all(),
            ],
            'orders_to_prepare' => Order::query()->whereIn('status', [OrderStatus::Paid->value, OrderStatus::Preparing->value])->count(),
            'orders_ready_for_pickup' => Order::query()->where('status', OrderStatus::ReadyForPickup->value)->count(),
            /** @var list<array{date: string, transactions: int, total: int}> */
            'chart_7d' => $this->dailyTotals(ReportRange::lastDays(7)),
            /** @var list<array{date: string, transactions: int, total: int}> */
            'chart_30d' => $this->dailyTotals(ReportRange::lastDays(30)),
            /** @var list<array{id: int, number: string, source: SaleSource, status: SaleStatus, total: int, cashier: string, member: array{id: int, member_number: string, name: string}|null, payment_methods: list<PaymentMethod>, completed_at: string}> */
            'recent_sales' => Sale::query()->with(['cashier', 'member', 'payments'])->latest('completed_at')->orderByDesc('id')->limit(10)->get()
                ->map(fn (Sale $sale) => [
                    'id' => $sale->id,
                    'number' => $sale->number,
                    'source' => $sale->source,
                    'status' => $sale->status,
                    'total' => $sale->total,
                    'cashier' => $sale->cashier->name,
                    'member' => $sale->member === null ? null : ['id' => $sale->member->id, 'member_number' => $sale->member->member_number, 'name' => $sale->member->name],
                    'payment_methods' => $sale->payments->map(fn (SalePayment $payment) => $payment->method->value)->unique()->values()->all(),
                    'completed_at' => $sale->completed_at->toIso8601String(),
                ])->all(),
            'top_products_30d' => $this->products(ReportRange::lastDays(30))->limit(5)->get()
                ->map(fn (object $row) => ['product_id' => (int) $row->product_id, 'name' => (string) $row->name, 'quantity' => (int) $row->quantity, 'revenue' => (int) $row->revenue])
                ->all(),
        ];
    }

    /**
     * @return list<array{date: string, transactions: int, total: int}>
     */
    private function dailyTotals(ReportRange $range): array
    {
        $rows = $this->completedSales($range)
            ->selectRaw('DATE(DATE_ADD(sales.completed_at, INTERVAL ? MINUTE)) AS day, COUNT(*) AS count, SUM(total) AS total', [ReportRange::offsetMinutes()])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        return array_map(fn (string $date) => [
            'date' => $date,
            'transactions' => (int) $rows->get($date)?->getAttribute('count'),
            'total' => (int) $rows->get($date)?->getAttribute('total'),
        ], $range->dates());
    }

    /**
     * @return Builder<Sale>
     */
    private function completedSales(ReportRange $range): Builder
    {
        return Sale::query()
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()]);
    }

    /**
     * @return Builder<SaleItem>
     */
    private function cost(ReportRange $range): Builder
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()]);
    }
}
