<?php

namespace Tests\Unit;

use App\Models\Booking;
use App\Models\Transaction;
use App\Services\BookingPriceService;
use Tests\TestCase;

class BookingDepositPricingTest extends TestCase
{
    public function test_effective_total_price_excludes_deposit_on_clean_booking(): void
    {
        $booking = new Booking([
            'base_price' => 12000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'deposit_amount' => 750000,
            'total_price' => 12000000,
            'pricing_breakdown' => ['breakfast_total' => 0],
        ]);

        $this->assertSame(12000000.0, BookingPriceService::effectiveTotalPrice($booking));
    }

    public function test_effective_total_price_strips_deposit_from_legacy_inflated_total_price(): void
    {
        $booking = new Booking([
            'base_price' => 12000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'deposit_amount' => 750000,
            'total_price' => 12750000,
            'pricing_breakdown' => ['breakfast_total' => 0],
        ]);

        $this->assertSame(12000000.0, BookingPriceService::effectiveTotalPrice($booking));
    }

    public function test_effective_total_price_preserves_breakfast_and_discount_while_stripping_deposit(): void
    {
        $booking = new Booking([
            'base_price' => 1000000,
            'discount_amount' => 100000,
            'tax_amount' => 0,
            'deposit_amount' => 50000,
            'total_price' => 1150000, // 900k + 200k breakfast + 50k legacy deposit
            'pricing_breakdown' => ['breakfast_total' => 200000],
        ]);

        $this->assertSame(1100000.0, BookingPriceService::effectiveTotalPrice($booking));
    }

    public function test_transaction_non_deposit_scope_filters_out_deposit_rows(): void
    {
        $sql = Transaction::withoutGlobalScopes()->nonDeposit()->toSql();

        $this->assertStringContainsString('transactions`.`is_deposit` = ?', $sql);
        $this->assertStringContainsString('transactions`.`is_deposit` is null', strtolower($sql));
    }
}
