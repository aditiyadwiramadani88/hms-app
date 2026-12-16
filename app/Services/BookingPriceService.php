<?php

namespace App\Services;

use App\Models\Booking;

class BookingPriceService
{
    /**
     * Resolve effective room-only total from booking columns (strictly excluding security deposit).
     *
     * App invariant: bookings.total_price = base_price - discount + tax + breakfast (NO deposit).
     * If a legacy booking still has deposit_amount baked into total_price, strip it here so
     * Grand Total never includes refundable security deposits.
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

            if ($roomNet >= 0 && abs($totalPrice - ($roomNet + $depositAmount)) <= 1) {
                $totalPrice = $roomNet;
            }
        }

        return max(0, $totalPrice);
    }

    /**
     * Total billable amount for a booking (room + manual extra charges + POS orders).
     * Refundable deposits are strictly informational guarantees and are NEVER included.
     */
    public static function grandTotal(Booking $booking): float
    {
        $manualCharges = $booking->transactions()
            ->where('type', 'charge')
            ->where('status', 'success')
            ->whereNull('reference_id')
            ->where(function ($q) {
                $q->where('is_deposit', false)->orWhereNull('is_deposit');
            })
            ->sum('amount');

        $posTotal = $booking->posOrders()
            ->where('status', '!=', 'cancelled')
            ->sum('total_amount');

        return static::effectiveTotalPrice($booking) + (float) $manualCharges + (float) $posTotal;
    }

    /**
     * Total non-deposit payments received for this booking.
     */
    public static function totalPaid(Booking $booking): float
    {
        return (float) $booking->transactions()
            ->where('type', 'payment')
            ->where('status', 'success')
            ->where(function ($q) {
                $q->where('is_deposit', false)->orWhereNull('is_deposit');
            })
            ->sum('amount');
    }

    public static function remainingBalance(Booking $booking): float
    {
        return max(0, round(static::grandTotal($booking) - static::totalPaid($booking), 2));
    }
}
