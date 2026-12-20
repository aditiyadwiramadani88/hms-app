<?php

namespace Tests\Unit;

use App\Models\Transaction;
use App\Services\ReportService;
use Tests\TestCase;

class RevenueReportExpensesTest extends TestCase
{
    public function test_expenses_use_operational_expense_transactions_and_exclude_purchases(): void
    {
        $start = now()->startOfMonth();
        $end = now()->endOfMonth();
        $hotelId = session('active_hotel_id') ?? active_hotel_id();

        $report = app(ReportService::class)->getRevenueReport($start, $end);

        $expenseTx = Transaction::whereBetween('created_at', [$start, $end])
            ->where('type', 'expense')
            ->where('status', 'success')
            ->nonDeposit()
            ->when($hotelId, fn ($q) => $q->where('hotel_id', $hotelId))
            ->sum('amount');

        // Financial report expenses must reflect actual cash/bank Expense transactions
        // only — Purchase orders and warehouse transfers are stock movements without cash.
        $this->assertEqualsWithDelta((float) $expenseTx, $report['expenses'], 0.01);
    }
}
