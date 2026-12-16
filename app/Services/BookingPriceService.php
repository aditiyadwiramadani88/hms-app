<?php

namespace App\Services;

use App\Models\Booking;

class BookingPriceService
{
    /**
     * Resolve effective room + security deposit total from booking columns.
     *
     * App invariant: bookings.total_price = base_price - discount + tax + breakfast + deposit_amount.
     * If a legacy/edited booking stored total_price without deposit_amount, add deposit_amount
     * so grandTotal never drops the deposit.
     */
    public static function effectiveTotalPrice(Booking $booking): float
    {
        $totalPrice = (float) $booking->total_price;
        $depositAmount = (float) ($booking->deposit_amount ?? 0);

        if ($depositAmount > 0) {
            $breakfastTotal = is_array($booking->pricing_breakdown)
                ? (float) ($booking->pricing_breakdown['breakfast_total'] ?? 0)
                : 0;
            $roomNet = max(0, (float) $booking->base_price - (float) $booking->discount_amount)
                + (float) $booking->tax_amount
                + $breakfastTotal;

            if ($roomNet > 0 && abs($totalPrice - $roomNet) <= 1) {
                $totalPrice += $depositAmount;
            }
        }

        return $totalPrice;
    }

    public static function grandTotal(Booking $booking): float
    {
        $manualCharges = $booking->transactions()
            ->where('type', 'charge')
            ->where('status', 'success')
            ->whereNull('reference_id')
            ->where('is_deposit', false)
            ->sum('amount');

        $posTotal = $booking->posOrders()
            ->where('status', '!=', 'cancelled')
            ->sum('total_amount');

        // total_price already includes the deposit set at booking creation
        // (DEPOSIT-{id} charge) — only add deposit charges made afterwards
        // (e.g. via Add Charge mid-stay), or DEPOSIT-{id} if deposit_amount column is 0 on active booking.
        $depositAmount = (float) ($booking->deposit_amount ?? 0);
        $extraDeposit = $booking->transactions()
            ->where('type', 'charge')
            ->where('is_deposit', true)
            ->where(function ($q) use ($booking, $depositAmount) {
                $q->whereNull('reference_id');
                if ($depositAmount > 0 || $booking->status === 'checked_out') {
                    $q->orWhere('reference_id', '!=', 'DEPOSIT-' . $booking->id);
                } else {
                    $q->orWhere('reference_id', '!=', '');
                }
            })
            ->sum('amount');

        return static::effectiveTotalPrice($booking) + $manualCharges + $posTotal + $extraDeposit;
    }

    public static function remainingBalance(Booking $booking): float
    {
        $totalPaid = $booking->transactions()
            ->where('type', 'payment')
            ->where('status', 'success')
            ->sum('amount');

        return max(0, round(static::grandTotal($booking) - $totalPaid, 2));
    }
}
