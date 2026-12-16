<?php

namespace Tests\Unit;

use App\Models\Booking;
use App\Services\BookingPriceService;
use Tests\TestCase;

class BookingDepositPricingTest extends TestCase
{
    public function test_effective_total_price_keeps_total_when_deposit_already_included(): void
    {
        $booking = new Booking([
            'base_price' => 12000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'deposit_amount' => 750000,
            'total_price' => 12750000,
            'pricing_breakdown' => ['breakfast_total' => 0],
        ]);

        $this->assertSame(12750000.0, BookingPriceService::effectiveTotalPrice($booking));
    }

    public function test_effective_total_price_adds_missing_deposit_when_total_equals_room_net(): void
    {
        $booking = new Booking([
            'base_price' => 10000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'deposit_amount' => 750000,
            'total_price' => 10000000,
            'pricing_breakdown' => ['breakfast_total' => 0],
        ]);

        $this->assertSame(10750000.0, BookingPriceService::effectiveTotalPrice($booking));
    }

    public function test_effective_total_price_accounts_for_breakfast_and_discount(): void
    {
        $booking = new Booking([
            'base_price' => 1000000,
            'discount_amount' => 100000,
            'tax_amount' => 0,
            'deposit_amount' => 50000,
            'total_price' => 1100000, // 900k + 200k breakfast, missing 50k deposit
            'pricing_breakdown' => ['breakfast_total' => 200000],
        ]);

        $this->assertSame(1150000.0, BookingPriceService::effectiveTotalPrice($booking));
    }
}
