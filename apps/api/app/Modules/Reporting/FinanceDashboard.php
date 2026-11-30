<?php

namespace App\Modules\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class FinanceDashboard
{
    /** @return array<string,mixed> */
    public static function summary(string $from, string $until, ?string $method, string $interval): array
    {
        $rows = FinanceReport::ledger($from, $until, $method)
            ->selectRaw("selling_method, date_trunc(?, posted_at AT TIME ZONE 'Asia/Jakarta')::date as period,
                sum(greatest(amount, 0)) as paid, -sum(least(amount, 0)) as refunded", [$interval])
            ->groupBy('selling_method', 'period')->get();
        $amounts = static fn ($group) => ['paid_amount' => (int) $group->sum('paid'),
            'refund_amount' => (int) $group->sum('refunded'), 'net_amount' => (int) $group->sum('paid') - (int) $group->sum('refunded')];
        $byMethod = [];
        foreach (FinanceReport::METHODS as $slug => $value) {
            if ($method === null || $method === $value) {
                $byMethod[] = ['method' => $slug, ...$amounts($rows->where('selling_method', $value))];
            }
        }
        $start = CarbonImmutable::parse($from)->setTimezone('Asia/Jakarta');
        $period = $interval === 'month' ? $start->startOfMonth() : $start;
        $end = CarbonImmutable::parse($until);
        $trend = [];
        while ($period->lt($end)) {
            $date = $period->toDateString();
            $trend[] = ['period' => $date, ...$amounts($rows->where('period', $date))];
            $period = $interval === 'month' ? $period->addMonth() : $period->addDay();
        }

        // Receivables are current, independent of the cash-flow date filter.
        $asOf = now()->toISOString();
        $open = DB::table('invoices as i')->join('orders as o', 'o.id', '=', 'i.order_id')
            ->leftJoin('payment_allocations as a', fn (JoinClause $join) => $join->on('a.invoice_id', '=', 'i.id')->whereNotNull('a.applied_at'))
            ->where('i.status', 'ISSUED')->whereNotIn('o.status', ['CANCELLED', 'EXPIRED'])
            ->when($method, fn ($q) => $q->where('o.selling_method', $method))
            ->selectRaw('i.due_at, i.total_amount - coalesce(a.amount, 0) as remaining');
        $aging = DB::query()->fromSub($open, 'open')->where('remaining', '>', 0)
            ->selectRaw('sum(remaining) filter (where due_at > ?) as upcoming, sum(remaining) filter (where due_at <= ?) as overdue', [$asOf, $asOf])->first();

        return [...$amounts($rows), 'by_method' => $byMethod, 'trend' => $trend,
            'receivables' => ['as_of' => $asOf, 'upcoming_amount' => (int) $aging->upcoming, 'overdue_amount' => (int) $aging->overdue]];
    }
}
