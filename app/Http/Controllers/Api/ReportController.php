<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\StockAlert;
use App\Services\BusinessClock;
use App\Services\Cash;
use App\Support\Dec;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function __construct(private readonly BusinessClock $clock) {}

    /** Ventas de un periodo (fechas de negocio de la sucursal). */
    public function sales(Request $request): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        $today = $this->clock->today($branchId);
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
            throw new BusinessRuleException('Elige un periodo de máximo un año.', 'range_too_long', 422, [], 'to');
        }

        $orders = fn () => DB::table('orders')->where('branch_id', $branchId)->whereBetween('business_date', [$from, $to]);
        $valid = fn () => $orders()->where('status', '!=', 'cancelled');
        $sold = fn () => $valid()->where('payment_status', '!=', 'courtesy');

        $totals = $sold()->selectRaw('COUNT(*) AS orders, COALESCE(SUM(total),0) AS sales, COALESCE(SUM(discount + points_discount),0) AS discounts, COALESCE(SUM(delivery_fee),0) AS delivery_fees')->first();
        $courtesy = $valid()->where('payment_status', 'courtesy')->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS value')->first();
        $cancelled = $orders()->where('status', 'cancelled')->selectRaw('COUNT(*) AS n, COALESCE(SUM(total),0) AS value')->first();

        $orderIds = $valid()->select('id');
        $cost = DB::table('inventory_movements')
            ->whereIn('order_item_id', DB::table('order_items')->whereIn('order_id', $orderIds)->select('id'))
            ->whereIn('type', ['sale', 'sale_cancel'])
            ->selectRaw('COALESCE(SUM(-quantity * unit_cost), 0) AS cost')->value('cost');

        $payments = DB::table('order_payments')->whereIn('order_id', $orderIds)->whereNull('voided_at')
            ->selectRaw('method, COUNT(*) AS count, SUM(amount) AS total')->groupBy('method')->get();

        $products = DB::table('order_items')->whereIn('order_id', $sold()->select('id'))->whereNull('parent_item_id')
            ->selectRaw('COALESCE(size_id, 0) AS size_id, COALESCE(combo_id, 0) AS combo_id, MIN(name) AS name, SUM(quantity) AS quantity, SUM(line_total) AS total')
            ->groupBy('size_id', 'combo_id')->orderByDesc('total')->limit(20)->get()
            ->map(fn ($r) => ['name' => preg_replace('/\s*\(.*\)$/', '', $r->name), 'quantity' => (int) $r->quantity, 'total' => (string) Dec::money($r->total)]);

        $sales = Dec::money($totals->sales);
        $costMoney = Dec::money($cost);

        return response()->json([
            'from' => $from, 'to' => $to,
            'orders' => (int) $totals->orders,
            'sales' => (string) $sales,
            'average_ticket' => (string) ((int) $totals->orders > 0 ? Dec::div($sales, $totals->orders, 2) : Dec::money(0)),
            'discounts' => (string) Dec::money($totals->discounts),
            'delivery_fees' => (string) Dec::money($totals->delivery_fees),
            'estimated_cost' => (string) $costMoney,
            'estimated_profit' => (string) $sales->minus(Dec::money($totals->delivery_fees))->minus($costMoney),
            'courtesy' => ['count' => (int) $courtesy->n, 'value' => (string) Dec::money($courtesy->value)],
            'cancelled' => ['count' => (int) $cancelled->n, 'value' => (string) Dec::money($cancelled->value)],
            'by_day' => $sold()->selectRaw('business_date AS date, COUNT(*) AS orders, SUM(total) AS total')->groupBy('business_date')->orderBy('business_date')->get()
                ->map(fn ($r) => ['date' => $r->date, 'orders' => (int) $r->orders, 'total' => (string) Dec::money($r->total)]),
            'by_hour' => $this->byHour($branchId, $sold()),
            'by_type' => $sold()->selectRaw('type, COUNT(*) AS orders, SUM(total) AS total')->groupBy('type')->get(),
            'by_channel' => $sold()->selectRaw('channel, COUNT(*) AS orders, SUM(total) AS total')->groupBy('channel')->get(),
            'by_payment_method' => $payments,
            'top_products' => $products,
        ]);
    }

    /** Pantalla de inicio del administrador: cómo va el día. */
    public function dashboard(Request $request, Cash $cash): JsonResponse
    {
        $branchId = $request->user()->branch_id;
        $today = $this->clock->today($branchId);
        $todayOrders = Order::query()->where('branch_id', $branchId)->where('business_date', $today);
        $session = $cash->current($branchId);
        $week = DB::table('orders')->where('branch_id', $branchId)->where('status', '!=', 'cancelled')->where('payment_status', '!=', 'courtesy')
            ->where('business_date', '>=', CarbonImmutable::parse($today)->subDays(6)->toDateString())
            ->selectRaw('business_date AS date, COUNT(*) AS orders, SUM(total) AS total')->groupBy('business_date')->pluck('total', 'date');

        return response()->json([
            'date' => $today,
            'sales' => (string) Dec::money((clone $todayOrders)->where('status', '!=', 'cancelled')->where('payment_status', '!=', 'courtesy')->sum('total')),
            'orders' => (clone $todayOrders)->where('status', '!=', 'cancelled')->count(),
            'active_orders' => (clone $todayOrders)->whereIn('status', ['confirmed', 'preparing', 'ready', 'out_for_delivery'])->count(),
            'unpaid_orders' => (clone $todayOrders)->whereIn('payment_status', ['unpaid', 'partial'])->where('status', '!=', 'cancelled')->count(),
            'cancelled_orders' => (clone $todayOrders)->where('status', 'cancelled')->count(),
            'cash' => $session ? ['open' => true, 'id' => $session->id, 'expected_cash' => $cash->summary($session)['expected_cash'], 'opened_at' => $session->opened_at] : ['open' => false],
            'alerts' => StockAlert::query()->where('branch_id', $branchId)->whereNull('resolved_at')
                ->selectRaw('type, COUNT(*) AS n')->groupBy('type')->pluck('n', 'type'),
            'last_7_days' => collect(range(6, 0))->map(function (int $back) use ($today, $week) {
                $date = CarbonImmutable::parse($today)->subDays($back)->toDateString();

                return ['date' => $date, 'total' => (string) Dec::money($week[$date] ?? 0)];
            }),
        ]);
    }

    public function audit(Request $request): JsonResponse
    {
        return response()->json(AuditLog::query()->where('branch_id', $request->user()->branch_id)
            ->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
            ->when($request->filled('action'), fn ($q) => $q->where('action', 'like', $request->string('action').'%'))
            ->when($request->filled('entity_type'), fn ($q) => $q->where('entity_type', $request->string('entity_type'))->when($request->filled('entity_id'), fn ($w) => $w->where('entity_id', $request->integer('entity_id'))))
            ->orderByDesc('audit_logs.id')
            ->select('audit_logs.*', 'users.name as user_name')
            ->paginate($this->perPage($request, 50)));
    }

    private function byHour(int $branchId, $query): array
    {
        // Hora local de la sucursal: se convierte en PHP para no depender de las tablas de zonas de MariaDB.
        $tz = $this->clock->timezone($branchId);
        $hours = array_fill(0, 24, ['orders' => 0, 'total' => Dec::money(0)]);
        foreach ($query->get(['confirmed_at', 'total']) as $row) {
            $h = (int) CarbonImmutable::parse($row->confirmed_at, 'UTC')->setTimezone($tz)->format('G');
            $hours[$h]['orders']++;
            $hours[$h]['total'] = $hours[$h]['total']->plus(Dec::money($row->total));
        }

        return collect($hours)->map(fn ($v, $h) => ['hour' => $h, 'orders' => $v['orders'], 'total' => (string) $v['total']])
            ->filter(fn ($v) => $v['orders'] > 0)->values()->all();
    }
}
