<?php

namespace Tests\Unit;

use App\Services\PricingService;
use Carbon\Carbon;
use Tests\TestCase;

class MonthlyExtendPricingTest extends TestCase
{
    private PricingService $pricingService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pricingService = new PricingService();
    }

    public function test_full_calendar_month_in_31_day_month_charges_exact_monthly_rate(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-12-11'),
            Carbon::parse('2027-01-11')
        );

        $this->assertSame(31, $result['additional_days']);
        $this->assertSame(1, $result['full_months']);
        $this->assertSame(0, $result['remaining_days']);
        $this->assertSame(2000000.0, $result['additional_cost']);
        $this->assertSame('1 bulan (31 hari)', $result['duration_label']);
    }

    public function test_full_calendar_month_in_february_charges_exact_monthly_rate(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-02-01'),
            Carbon::parse('2026-03-01')
        );

        $this->assertSame(28, $result['additional_days']);
        $this->assertSame(1, $result['full_months']);
        $this->assertSame(0, $result['remaining_days']);
        $this->assertSame(2000000.0, $result['additional_cost']);
        $this->assertSame('1 bulan (28 hari)', $result['duration_label']);
    }

    public function test_end_of_month_extension_handles_shorter_month_without_overflow(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-01-31'),
            Carbon::parse('2026-02-28')
        );

        $this->assertSame(28, $result['additional_days']);
        $this->assertSame(1, $result['full_months']);
        $this->assertSame(0, $result['remaining_days']);
        $this->assertSame(2000000.0, $result['additional_cost']);
    }

    public function test_multiple_full_months_charges_exact_multiple(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-12-11'),
            Carbon::parse('2027-03-11')
        );

        $this->assertSame(90, $result['additional_days']);
        $this->assertSame(3, $result['full_months']);
        $this->assertSame(0, $result['remaining_days']);
        $this->assertSame(6000000.0, $result['additional_cost']);
        $this->assertSame('3 bulan (90 hari)', $result['duration_label']);
    }

    public function test_full_month_plus_extra_days_prorates_only_remaining_days(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-12-11'),
            Carbon::parse('2027-01-21')
        );

        $this->assertSame(41, $result['additional_days']);
        $this->assertSame(1, $result['full_months']);
        $this->assertSame(10, $result['remaining_days']);
        $this->assertSame(2666667.0, $result['additional_cost']);
        $this->assertSame('1 bulan 10 hari (41 hari)', $result['duration_label']);
    }

    public function test_partial_month_under_one_month_uses_daily_prorata(): void
    {
        $result = $this->pricingService->calculateMonthlyExtension(
            2000000,
            Carbon::parse('2026-12-11'),
            Carbon::parse('2026-12-26')
        );

        $this->assertSame(15, $result['additional_days']);
        $this->assertSame(0, $result['full_months']);
        $this->assertSame(15, $result['remaining_days']);
        $this->assertSame(1000000.0, $result['additional_cost']);
        $this->assertSame('15 hari (prorata)', $result['duration_label']);
    }
}
