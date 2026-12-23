<?php

namespace App\Services;

use App\Enums\MemberStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleSource;
use App\Enums\SaleStatus;
use App\Enums\StocktakeStatus;
use App\Enums\StoreCreditStatus;
use App\Http\Support\ReportRange;
use App\Models\Member;
use App\Models\Order;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StocktakeItem;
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
            /** @var list<array{method: 'cash'|'qris'|'wallet'|'credit', transactions: int, amount: int}> */
            'by_payment_method' => array_map(fn (string $method) => [
                'method' => $method,
                'transactions' => (int) ($byMethod->get($method)->count ?? 0),
                'amount' => (int) ($byMethod->get($method)->amount ?? 0),
            ], ['cash', 'qris', 'wallet', 'credit']),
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
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->where('sales.status', SaleStatus::Completed->value)
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()])
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id AS product_id, MAX(sale_items.sku) AS sku, MAX(sale_items.name) AS name, MAX(categories.name) AS category, MAX(sale_items.unit_name) AS unit, SUM(sale_items.quantity) AS quantity, SUM(sale_items.total) AS revenue, SUM(sale_items.unit_cost * sale_items.quantity) AS cost, COUNT(DISTINCT sales.id) AS transactions')
            ->selectRaw("(SELECT GROUP_CONCAT(product_barcodes.barcode ORDER BY product_barcodes.id SEPARATOR ', ') FROM product_barcodes WHERE product_barcodes.product_id = sale_items.product_id) AS barcodes")
            ->orderByDesc('quantity')
            ->orderBy('sale_items.product_id');
    }

    /**
     * Rekapitulasi belanja per anggota (format PUSKOPAD): anggota dengan ≥ 1 penjualan selesai dalam rentang, jumlah
     * transaksi, nominal per metode bayar, total belanja, dan jasa (total item − harga beli snapshot × qty).
     * Transaksi tanpa anggota tidak masuk. Urut nama.
     */
    public function memberPurchases(ReportRange $range, ?string $search = null, ?int $workUnitId = null, ?int $rankId = null, ?int $satkerId = null): QueryBuilder
    {
        $completed = fn (QueryBuilder $q) => $q->where('sales.status', SaleStatus::Completed->value)
            ->whereNotNull('sales.member_id')
            ->whereBetween('sales.completed_at', [$range->startUtc(), $range->endUtc()]);

        $sales = $completed(DB::table('sales'))
            ->groupBy('sales.member_id')
            ->selectRaw('sales.member_id, COUNT(*) AS transactions, SUM(sales.total) AS total');

        $paid = fn (PaymentMethod $m) => "COALESCE(SUM(CASE WHEN sale_payments.method = '{$m->value}' THEN sale_payments.amount END), 0)";
        $payments = $completed(DB::table('sale_payments')->join('sales', 'sales.id', '=', 'sale_payments.sale_id'))
            ->groupBy('sales.member_id')
            ->selectRaw("sales.member_id, {$paid(PaymentMethod::Cash)} AS cash, {$paid(PaymentMethod::Wallet)} AS wallet, {$paid(PaymentMethod::Qris)} AS qris, {$paid(PaymentMethod::Credit)} AS credit");

        $service = $completed(DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id'))
            ->groupBy('sales.member_id')
            ->selectRaw('sales.member_id, SUM(CAST(sale_items.total AS SIGNED) - CAST(sale_items.unit_cost AS SIGNED) * CAST(sale_items.quantity AS SIGNED)) AS service');

        return DB::table('members')
            ->joinSub($sales, 's', 's.member_id', '=', 'members.id')
            ->leftJoinSub($payments, 'p', 'p.member_id', '=', 'members.id')
            ->leftJoinSub($service, 'j', 'j.member_id', '=', 'members.id')
            ->leftJoin('ranks', 'ranks.id', '=', 'members.rank_id')
            ->when($search !== null && $search !== '', fn (QueryBuilder $q) => $q->where(fn (QueryBuilder $q) => $q
                ->where('members.member_number', $search)
                ->orWhere('members.name', 'like', '%'.addcslashes((string) $search, '%_\\').'%')))
            ->when($workUnitId !== null, fn (QueryBuilder $q) => $q->where('members.work_unit_id', $workUnitId))
            ->when($rankId !== null, fn (QueryBuilder $q) => $q->where('members.rank_id', $rankId))
            ->when($satkerId !== null, fn (QueryBuilder $q) => $q->where('members.satker_id', $satkerId))
            ->select('members.id', 'members.member_number', 'members.name', 'ranks.name AS rank_name')
            ->selectRaw('s.transactions, s.total, COALESCE(p.cash, 0) AS cash, COALESCE(p.wallet, 0) AS wallet, COALESCE(p.qris, 0) AS qris, COALESCE(p.credit, 0) AS credit, COALESCE(j.service, 0) AS service')
            ->orderBy('members.name')
            ->orderBy('members.id');
    }

    /**
     * Riwayat pembelian (format PUSKOPAD): menambah `item_quantity`, `cost_value`, dan `selling_value` (qty × harga jual
     * produk saat ini) ke query pembelian. Urut tanggal pembelian.
     *
     * @param  Builder<Purchase>  $query
     * @return Builder<Purchase>
     */
    public function purchaseHistory(Builder $query): Builder
    {
        $sellingValue = DB::table('purchase_items')
            ->join('products', 'products.id', '=', 'purchase_items.product_id')
            ->whereColumn('purchase_items.purchase_id', 'purchases.id')
            ->selectRaw('COALESCE(SUM(purchase_items.quantity * products.selling_price), 0)');

        return $query->withSum('items as item_quantity', 'quantity')
            ->withSum('items as cost_value', 'subtotal')
            ->selectSub($sellingValue, 'selling_value')
            ->orderBy('purchased_on')
            ->orderBy('id');
    }

    /**
     * Barang dari opname yang dikonfirmasi dalam rentang, dengan `stocktake_number`, `confirmed_at`, dan `counter_name`.
     *
     * @return Builder<StocktakeItem>
     */
    public function stocktakeItems(ReportRange $range): Builder
    {
        return StocktakeItem::query()
            ->join('stocktakes', 'stocktakes.id', '=', 'stocktake_items.stocktake_id')
            ->join('users', 'users.id', '=', 'stocktake_items.counted_by')
            ->with('product')
            ->select('stocktake_items.*', 'stocktakes.number AS stocktake_number', 'stocktakes.confirmed_at AS confirmed_at', 'users.name AS counter_name')
            ->where('stocktakes.status', StocktakeStatus::Confirmed->value)
            ->whereBetween('stocktakes.confirmed_at', [$range->startUtc(), $range->endUtc()])
            ->orderBy('stocktakes.confirmed_at')
            ->orderBy('stocktake_items.id');
    }

    /**
     * Rekapitulasi bulanan toko (format PUSKOPAD) untuk periode `YYYY-MM` (zona toko).
     *
     * @return array{period: string, transactions: int, sales: array{total: int, cash: int, credit: int, coupon: int, wallet: int, transfer: int}, cost: int, quantity: int, purchases: array{count: int, total: int}, service: int}
     */
    public function monthly(string $period): array
    {
        $range = ReportRange::month($period);
        $sales = $this->completedSales($range)->toBase()
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS total')->first();
        $items = $this->cost($range)->toBase()
            ->selectRaw('COALESCE(SUM(sale_items.unit_cost * sale_items.quantity), 0) AS cost, COALESCE(SUM(sale_items.quantity), 0) AS quantity')->first();
        $methods = $this->completedSales($range)->toBase()
            ->join('sale_payments', 'sale_payments.sale_id', '=', 'sales.id')
            ->groupBy('sale_payments.method')
            ->selectRaw('sale_payments.method AS method, SUM(sale_payments.amount) AS amount')
            ->pluck('amount', 'method');
        $purchases = DB::table('purchases')
            ->whereNull('voided_at')
            ->whereBetween('purchased_on', [$range->from, $range->to])
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total_amount), 0) AS total')->first();

        $total = (int) ($sales->total ?? 0);
        $cost = (int) ($items->cost ?? 0);

        return [
            'period' => $period,
            'transactions' => (int) ($sales->count ?? 0),
            'sales' => [
                'total' => $total,
                'cash' => (int) ($methods[PaymentMethod::Cash->value] ?? 0),
                'credit' => (int) ($methods[PaymentMethod::Credit->value] ?? 0),
                'coupon' => 0,
                'wallet' => (int) ($methods[PaymentMethod::Wallet->value] ?? 0),
                'transfer' => (int) ($methods[PaymentMethod::Qris->value] ?? 0),
            ],
            'cost' => $cost,
            'quantity' => (int) ($items->quantity ?? 0),
            'purchases' => ['count' => (int) ($purchases->count ?? 0), 'total' => (int) ($purchases->total ?? 0)],
            'service' => $total - $cost,
        ];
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

    /**
     * Limit kredit belanja anggota aktif: batas (khusus anggota, lalu pangkat, lalu bawaan), terpakai (pokok angsuran
     * kredit aktif yang belum dibayar), dan sisa.
     */
    public function storeCreditLimits(?string $search, ?int $rankId, ?int $satkerId, bool $withCreditOnly): QueryBuilder
    {
        $default = max(0, (int) config('koperasi.store_credit.default_limit'));

        return DB::table('members')
            ->leftJoinSub($this->unpaidCreditInstallments()->groupBy('store_credits.member_id')
                ->selectRaw('store_credits.member_id, SUM(store_credit_installments.principal) AS used'), 'u', 'u.member_id', '=', 'members.id')
            ->leftJoin('ranks', 'ranks.id', '=', 'members.rank_id')
            ->leftJoin('satkers', 'satkers.id', '=', 'members.satker_id')
            ->where('members.status', MemberStatus::Active->value)
            ->tap(fn (QueryBuilder $q) => $this->filterMembers($q, $search, $rankId, $satkerId))
            ->when($withCreditOnly, fn (QueryBuilder $q) => $q->where('u.used', '>', 0))
            ->select('members.id', 'members.member_number', 'members.name', 'ranks.name AS rank_name', 'satkers.name AS satker_name')
            ->selectRaw('COALESCE(members.credit_limit, ranks.credit_limit, ?) AS credit_limit', [$default])
            ->selectRaw("CASE WHEN members.credit_limit IS NOT NULL THEN 'member' WHEN ranks.credit_limit IS NOT NULL THEN 'rank' ELSE 'default' END AS limit_source")
            ->selectRaw('COALESCE(u.used, 0) AS used')
            ->selectRaw('GREATEST(CAST(COALESCE(members.credit_limit, ranks.credit_limit, ?) AS SIGNED) - CAST(COALESCE(u.used, 0) AS SIGNED), 0) AS available', [$default])
            ->orderBy('members.name')
            ->orderBy('members.id');
    }

    /**
     * Angsuran kredit belanja yang menunggak (belum dibayar, periode sebelum batas tunggakan), satu baris per bulan,
     * beserta sisa keseluruhan kreditnya.
     */
    public function storeCreditOverdue(string $cutoff, ?string $search): QueryBuilder
    {
        $remaining = $this->unpaidCreditInstallments()->groupBy('store_credit_installments.store_credit_id')
            ->selectRaw('store_credit_installments.store_credit_id, SUM(store_credit_installments.principal) AS principal, SUM(store_credit_installments.service) AS service');

        return $this->unpaidCreditInstallments()
            ->where('store_credit_installments.period', '<', $cutoff)
            ->join('members', 'members.id', '=', 'store_credits.member_id')
            ->joinSub($remaining, 'r', 'r.store_credit_id', '=', 'store_credits.id')
            ->tap(fn (QueryBuilder $q) => $this->filterMembers($q, $search, null, null))
            ->select('members.id AS member_id', 'members.member_number', 'members.name', 'store_credits.id AS credit_id', 'store_credits.number', 'store_credits.legacy_number', 'store_credits.created_at')
            ->selectRaw('r.principal AS remaining_principal, r.service AS remaining_service')
            ->addSelect('store_credit_installments.number AS installment_number', 'store_credit_installments.period', 'store_credit_installments.principal', 'store_credit_installments.service', 'store_credit_installments.deduction_failure')
            ->orderBy('members.name')
            ->orderBy('store_credits.id')
            ->orderBy('store_credit_installments.number');
    }

    /**
     * Anggota yang pernah memakai kredit belanja (kredit dibatalkan tidak dihitung): jumlah kredit, sisa hutang
     * (pokok + jasa belum dibayar), tunggakan, dan status `overdue` / `current` / `paid_off`.
     */
    public function storeCreditCustomers(string $cutoff, ?string $search, ?string $status): QueryBuilder
    {
        $credits = DB::table('store_credits')
            ->whereIn('status', [StoreCreditStatus::Active->value, StoreCreditStatus::PaidOff->value])
            ->groupBy('member_id')
            ->selectRaw('member_id, COUNT(*) AS credits');
        $unpaid = $this->unpaidCreditInstallments()->groupBy('store_credits.member_id')
            ->selectRaw('store_credits.member_id, SUM(store_credit_installments.principal + store_credit_installments.service) AS debt')
            ->selectRaw('COALESCE(SUM(CASE WHEN store_credit_installments.period < ? THEN store_credit_installments.principal + store_credit_installments.service END), 0) AS overdue', [$cutoff]);
        $statusSql = "CASE WHEN COALESCE(u.overdue, 0) > 0 THEN 'overdue' WHEN COALESCE(u.debt, 0) > 0 THEN 'current' ELSE 'paid_off' END";

        return DB::table('members')
            ->joinSub($credits, 'c', 'c.member_id', '=', 'members.id')
            ->leftJoinSub($unpaid, 'u', 'u.member_id', '=', 'members.id')
            ->tap(fn (QueryBuilder $q) => $this->filterMembers($q, $search, null, null))
            ->when($status !== null, fn (QueryBuilder $q) => $q->whereRaw("{$statusSql} = ?", [$status]))
            ->select('members.id', 'members.member_number', 'members.name')
            ->selectRaw("c.credits, COALESCE(u.debt, 0) AS debt, COALESCE(u.overdue, 0) AS overdue, {$statusSql} AS status")
            ->orderBy('members.name')
            ->orderBy('members.id');
    }

    private function unpaidCreditInstallments(): QueryBuilder
    {
        return DB::table('store_credit_installments')
            ->join('store_credits', 'store_credits.id', '=', 'store_credit_installments.store_credit_id')
            ->where('store_credits.status', StoreCreditStatus::Active->value)
            ->whereNull('store_credit_installments.paid_at');
    }

    private function filterMembers(QueryBuilder $query, ?string $search, ?int $rankId, ?int $satkerId): void
    {
        $query
            ->when($search !== null && $search !== '', fn (QueryBuilder $q) => $q->where(fn (QueryBuilder $q) => $q
                ->where('members.member_number', $search)
                ->orWhere('members.name', 'like', '%'.addcslashes((string) $search, '%_\\').'%')))
            ->when($rankId !== null, fn (QueryBuilder $q) => $q->where('members.rank_id', $rankId))
            ->when($satkerId !== null, fn (QueryBuilder $q) => $q->where('members.satker_id', $satkerId));
    }
}
