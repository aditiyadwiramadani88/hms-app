<?php

namespace Tests\Unit;

use App\Models\Hotel;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Models\User;
use App\Services\ReportService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RevenueReportExpensesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_expenses_include_received_purchases_and_operational_expense_transactions(): void
    {
        $hotel = Hotel::firstOrFail();
        $user = User::firstOrFail();
        $this->actingAs($user);
        session(['active_hotel_id' => $hotel->id]);

        $start = now()->startOfMonth();
        $end = now()->endOfMonth();

        // Create a received PO (must be counted) and a draft PO (must NOT be counted)
        $receivedPo = Purchase::create([
            'hotel_id' => $hotel->id,
            'supplier_id' => null,
            'category' => Purchase::CATEGORY_PRODUK,
            'user_id' => $user->id,
            'purchase_date' => now()->toDateString(),
            'status' => 'received',
            'total_amount' => 75000,
            'purchase_number' => 'PO-REV-TEST-' . uniqid(),
        ]);

        Purchase::create([
            'hotel_id' => $hotel->id,
            'supplier_id' => null,
            'category' => Purchase::CATEGORY_PRODUK,
            'user_id' => $user->id,
            'purchase_date' => now()->toDateString(),
            'status' => 'draft',
            'total_amount' => 99999,
            'purchase_number' => 'PO-DRAFT-TEST-' . uniqid(),
        ]);

        $report = app(ReportService::class)->getRevenueReport($start, $end);

        $expectedPurchaseExpenses = (float) Purchase::where('hotel_id', $hotel->id)
            ->whereBetween('purchase_date', [$start->toDateString(), $end->toDateString()])
            ->where('status', 'received')
            ->sum('total_amount');

        $expectedOperationalExpenses = (float) Transaction::whereBetween('created_at', [$start, $end])
            ->where('type', 'expense')
            ->where('status', 'success')
            ->nonDeposit()
            ->where('hotel_id', $hotel->id)
            ->sum('amount');

        $this->assertEqualsWithDelta($expectedPurchaseExpenses, $report['purchase_expenses'], 0.01);
        $this->assertEqualsWithDelta($expectedOperationalExpenses, $report['operational_expenses'], 0.01);
        $this->assertEqualsWithDelta($expectedPurchaseExpenses + $expectedOperationalExpenses, $report['expenses'], 0.01);
        $this->assertTrue($report['purchases']->contains('id', $receivedPo->id));
        $this->assertEqualsWithDelta(
            round($report['realized_revenue'] - $report['refunds'] - $report['expenses'], 2),
            $report['net_profit'],
            0.01
        );
    }
}
