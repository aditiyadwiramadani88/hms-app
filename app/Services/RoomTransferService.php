<?php

namespace App\Services;

use App\Services\PricingService;

use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Room;
use App\Models\RoomTransfer;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class RoomTransferService
{
    /**
     * Preview the price calculation for a room transfer (no DB changes).
     */
    public function previewTransfer(Booking $booking, Room $newRoom, string $tier, ?Carbon $newCheckOut = null): array
    {
        $now = Carbon::now()->startOfDay();
        $checkIn = ($booking->actual_check_in ?? $booking->check_in)->copy()->startOfDay();
        $origCheckOut = $booking->check_out->copy()->startOfDay();

        // 1. Determine effective checkOut date
        if ($newCheckOut) {
            $checkOut = $newCheckOut->copy()->startOfDay();
        } else {
            if ($origCheckOut->lte($now)) {
                if (in_array($booking->stay_type, ['monthly', 'yearly'])) {
                    $candidate = $origCheckOut->copy()->addMonth();
                    while ($candidate->lte($now)) {
                        $candidate->addMonth();
                    }
                    $checkOut = $candidate;
                } else {
                    $checkOut = $now->copy()->addDay();
                }
            } else {
                $checkOut = $origCheckOut;
            }
        }

        // Total nights must match the updated duration
        $totalNights = max(1, (int) $checkIn->diffInDays($checkOut, false));
        $origTotalNights = max(1, (int) $checkIn->diffInDays($origCheckOut, false));

        // Nights already used in old room (bounded between 0 and original nights)
        $rawNightsUsed = (int) $checkIn->diffInDays($now, false);
        $nightsUsed = max(0, min($origTotalNights, $rawNightsUsed));
        // A room transfer cannot be for 0 nights in the new room
        $remainingNights = max(1, $totalNights - $nightsUsed);
        $totalNights = $nightsUsed + $remainingNights;
        $checkOut = $checkIn->copy()->addDays($totalNights);

        // Old room price calculation
        $breakdown = $booking->pricing_breakdown;
        if ($nightsUsed >= $origTotalNights) {
            $costOldRoom = (float) $booking->base_price;
            $oldPricePerNight = $origTotalNights > 0 ? round($costOldRoom / $origTotalNights, 2) : 0;
        } else {
            if ($booking->stay_type === 'monthly') {
                $costOldRoom = round((float) $booking->base_price * ($nightsUsed / $origTotalNights), 2);
            } else {
                $costOldRoom = 0;
                if (is_array($breakdown)) {
                    for ($i = 0; $i < $nightsUsed; $i++) {
                        if (isset($breakdown[$i]['price'])) {
                            $costOldRoom += (float) $breakdown[$i]['price'];
                        }
                    }
                }
                if ($costOldRoom <= 0 && $origTotalNights > 0) {
                    $costOldRoom = round(($booking->base_price / $origTotalNights) * $nightsUsed, 2);
                }
            }
            $oldPricePerNight = $nightsUsed > 0 ? round($costOldRoom / $nightsUsed, 2) : (float) ($booking->base_price / max(1, $origTotalNights));
        }

        // New room price per night based on tier / stay_type
        $newMonthlyRate = 0;
        $oldMonthlyRate = 0;

        if ($booking->stay_type === 'yearly') {
            $yearlyRate = (float) ($newRoom->yearly_price ?? (($newRoom->price_kos ? $newRoom->price_kos * 12 : 0) ?: ($newRoom->price_public * 365)));
            $newPricePerNight = round($yearlyRate / max(1, $origTotalNights), 2);
            $costNewRoom = round($remainingNights * $newPricePerNight, 2);
        } elseif ($booking->stay_type === 'monthly') {
            $pricingService = app(PricingService::class);
            $newMonthlyRate = (float) ($newRoom->price_kos ?? ($newRoom->roomType?->price_kos ?? ($newRoom->price_public * 30)));
            $oldMonthlyRate = (float) ($booking->room?->price_kos ?? ($booking->room?->roomType?->price_kos ?? 0));
            if ($oldMonthlyRate <= 0) {
                $origMonths = max(1, (int) round($origTotalNights / 30));
                $oldMonthlyRate = (float) $booking->base_price / $origMonths;
            }

            if ($nightsUsed >= $origTotalNights) {
                // Guest used all original nights in old room. New room is for the period from origCheckOut to checkOut.
                $newDuration = $pricingService->calculateMonthlyStayDurationAndCost($origCheckOut, $checkOut, $newMonthlyRate);
                $costNewRoom = (float) $newDuration['cost'];
                $newPricePerNight = $remainingNights > 0 ? round($costNewRoom / $remainingNights, 2) : $newDuration['daily_rate'];
            } else {
                // Mid-stay transfer
                if ($checkOut->equalTo($origCheckOut)) {
                    if ($newMonthlyRate == $oldMonthlyRate) {
                        $costNewRoom = max(0, (float) $booking->base_price - $costOldRoom);
                    } else {
                        $costNewRoom = round($newMonthlyRate * ($remainingNights / $origTotalNights), 2);
                    }
                } else {
                    $remNightsInCurrentPeriod = max(0, $origTotalNights - $nightsUsed);
                    $costRemCurrent = round($newMonthlyRate * ($remNightsInCurrentPeriod / $origTotalNights), 2);
                    $extCalc = $pricingService->calculateMonthlyStayDurationAndCost($origCheckOut, $checkOut, $newMonthlyRate);
                    $costNewRoom = $costRemCurrent + (float) $extCalc['cost'];
                }
                $newPricePerNight = $remainingNights > 0 ? round($costNewRoom / $remainingNights, 2) : round($newMonthlyRate / 30, 2);
            }
        } else {
            $newPricePerNight = match ($tier) {
                'sales' => (float) ($newRoom->price_sales ?? $newRoom->price_public ?? 0),
                'high_season' => (float) ($newRoom->price_high_season ?? $newRoom->price_public ?? 0),
                default => (float) ($newRoom->price_public ?? 0),
            };
            $costNewRoom = round($remainingNights * $newPricePerNight, 2);
        }

        $roomSubtotal = round($costOldRoom + $costNewRoom, 2);

        // Breakfast calculation
        $breakfastTotal = 0;
        if ($booking->include_breakfast) {
            $oldBreakfastPrice = $this->getBreakfastPrice($booking->room, $this->getOldTier($booking));
            $breakfastOld = $oldBreakfastPrice * $nightsUsed;

            $newBreakfastPrice = $this->getBreakfastPrice($newRoom, $tier);
            $breakfastNew = $newBreakfastPrice * $remainingNights;

            $breakfastTotal = $breakfastOld + $breakfastNew;
        }

        $discount = (float) ($booking->discount_amount ?? 0);

        // Tax calculation
        $taxAmount = 0;
        if (!$booking->tax_exempt && (float)$booking->tax_amount > 0) {
            $taxRate = (float)$booking->base_price > 0 ? ((float)$booking->tax_amount / (float)$booking->base_price) : 0.1;
            $taxAmount = round(max(0, $roomSubtotal - $discount) * $taxRate, 2);
        }

        $deposit = (float) ($booking->deposit_amount ?? 0);
        $newTotal = max(0, $roomSubtotal + $breakfastTotal + $taxAmount - $discount) + $deposit;
        $oldTotal = (float) $booking->total_price;

        if ($booking->stay_type === 'monthly' && $nightsUsed < $origTotalNights && $checkOut->equalTo($origCheckOut) && $newMonthlyRate == $oldMonthlyRate) {
            $priceDifference = 0;
            $newTotal = $oldTotal;
            $roomSubtotal = (float) $booking->base_price;
        } else {
            $priceDifference = round($newTotal - $oldTotal, 2);
        }

        return [
            'nights_used' => $nightsUsed,
            'remaining_nights' => $remainingNights,
            'new_checkout_date' => $checkOut->toDateString(),
            'old_price_per_night' => $oldPricePerNight,
            'new_price_per_night' => $newPricePerNight,
            'cost_old_room' => $costOldRoom,
            'cost_new_room' => $costNewRoom,
            'room_subtotal' => $roomSubtotal,
            'breakfast_total' => $breakfastTotal,
            'tax_amount' => $taxAmount,
            'deposit' => $deposit,
            'discount' => $discount,
            'old_total' => $oldTotal,
            'new_total' => $newTotal,
            'price_difference' => $priceDifference,
        ];
    }
    public function transfer(Booking $booking, Room $newRoom, string $tier, string $reason, ?string $notes = null, bool $chargeDifference = false, ?Carbon $newCheckOut = null): RoomTransfer
    {
        // Validations
        if ($booking->status !== 'checked_in') {
            throw new \Exception('Perpindahan kamar hanya dapat dilakukan untuk booking yang sudah check-in.');
        }

        if (in_array($newRoom->status, ['In-House', 'Checkin', 'Occupied', 'Maintenance', 'maintenance', 'Out of Order', 'out_of_order', 'Closed', 'closed'])) {
            throw new \Exception('Kamar tujuan tidak tersedia atau sedang ditempati.');
        }

        // Block transfer to dirty/unclean rooms — housekeeping must clean first
        if (in_array($newRoom->status, ['dirty', 'Dirty', 'Checkout', 'Room Refresh'])) {
            throw new \Exception('Kamar ' . $newRoom->room_number . ' belum dibersihkan (status: ' . $newRoom->status . '). Minta Housekeeping untuk membersihkan kamar terlebih dahulu sebelum pindah kamar.');
        }

        if ($newRoom->id === $booking->room_id) {
            throw new \Exception('Kamar tujuan harus berbeda dari kamar saat ini.');
        }

        if (in_array($booking->stay_type, ['monthly', 'yearly']) && !$newRoom->is_kos) {
            throw new \Exception('Kamar tujuan harus merupakan tipe kamar kos/bulanan/tahunan untuk reservasi ini.');
        }

        return DB::transaction(function () use ($booking, $newRoom, $tier, $reason, $notes, $chargeDifference, $newCheckOut) {
            $oldRoom = $booking->room;

            $preview = $this->previewTransfer($booking, $newRoom, $tier, $newCheckOut);
            // Update booking pricing:
            // 1. If it's a downgrade (cheaper), reduce the total price.
            // 2. If it's an extension, update pricing for the added nights.
            // 3. If it's an upgrade (more expensive), ONLY charge if chargeDifference is explicitly TRUE!
            $isDowngrade = $preview['price_difference'] < 0;
            $isUpgrade = $preview['price_difference'] > 0;
            $effectiveCheckOut = $newCheckOut ?: Carbon::parse($preview['new_checkout_date']);
            $hasExtension = $effectiveCheckOut->gt($booking->check_out);
            $shouldUpdatePricing = ($isUpgrade && $chargeDifference) || $isDowngrade || $hasExtension;

            $newBreakdown = $this->buildNewBreakdown($booking, $oldRoom, $newRoom, $tier, $preview, $shouldUpdatePricing);
            $newBasePrice = $shouldUpdatePricing
                ? ($preview['cost_old_room'] + $preview['cost_new_room'])
                : $booking->base_price;
            $newTotalPrice = $shouldUpdatePricing
                ? $preview['new_total']
                : $booking->total_price;
            
            $updateData = [
                'room_id' => $newRoom->id,
                'base_price' => $newBasePrice,
                'total_price' => $newTotalPrice,
                'pricing_breakdown' => $newBreakdown,
            ];

            if ($shouldUpdatePricing && isset($preview['tax_amount'])) {
                $updateData['tax_amount'] = $preview['tax_amount'];
            }

            if ($hasExtension || $newCheckOut) {
                $updateData['check_out'] = $effectiveCheckOut;
            }

            $booking->update($updateData);

            // Update BOOK-xxx transaction to match new total so remaining balance is updated
            if ($shouldUpdatePricing) {
                Transaction::where('booking_id', $booking->id)
                    ->where('reference_id', 'BOOK-' . $booking->id)
                    ->update(['amount' => $newTotalPrice]);
            }

            // Update room statuses
            $oldRoom->update(['status' => 'dirty']);
            $newRoom->update(['status' => 'In-House']);

            // Record transfer history
            $transfer = RoomTransfer::create([
                'hotel_id' => $booking->hotel_id,
                'booking_id' => $booking->id,
                'from_room_id' => $oldRoom->id,
                'to_room_id' => $newRoom->id,
                'transferred_at' => Carbon::now(),
                'reason' => $reason,
                'transferred_by' => Auth::id(),
                'nights_in_old_room' => $preview['nights_used'],
                'old_room_price_per_night' => $preview['old_price_per_night'],
                'new_room_price_per_night' => $preview['new_price_per_night'],
                'price_difference' => $shouldUpdatePricing ? $preview['price_difference'] : 0,
                'new_tier_applied' => $tier,
                'notes' => $notes,
            ]);

            // Audit Log
            AuditLog::create([
                'hotel_id' => $booking->hotel_id,
                'user_id' => Auth::id(),
                'action' => 'room_transfer',
                'model_type' => Booking::class,
                'model_id' => $booking->id,
                'description' => "Booking #{$booking->id} dipindahkan dari Kamar {$oldRoom->room_number} ke Kamar {$newRoom->room_number}. Alasan: {$reason}" . ($chargeDifference ? ' (dengan selisih harga)' : ' (gratis/tanpa selisih)'),
                'old_values' => ['room_id' => $oldRoom->id, 'room_number' => $oldRoom->room_number],
                'new_values' => ['room_id' => $newRoom->id, 'room_number' => $newRoom->room_number, 'charge_difference' => $chargeDifference],
            ]);

            return $transfer;
        });
    }

    private function getBreakfastPrice(?Room $room, string $tier): float
    {
        if (!$room) {
            return 0;
        }

        return match ($tier) {
            'sales' => (float) ($room->price_breakfast_sales ?? 0),
            'high_season' => (float) ($room->price_breakfast_high_season ?? 0),
            default => (float) ($room->price_breakfast_public ?? 0),
        };
    }

    private function getOldTier(Booking $booking): string
    {
        $breakdown = $booking->pricing_breakdown;
        if (is_array($breakdown) && isset($breakdown['tier_applied'])) {
            return $breakdown['tier_applied'];
        }
        if (is_array($breakdown) && isset($breakdown[0]['tier'])) {
            return $breakdown[0]['tier'];
        }
        return 'public';
    }

    private function buildNewBreakdown(Booking $booking, Room $oldRoom, Room $newRoom, string $tier, array $preview, bool $chargeDifference = true): array
    {
        $oldBreakdown = $booking->pricing_breakdown;
        $breakdown = [];
        $checkIn = ($booking->actual_check_in ?? $booking->check_in)->copy()->startOfDay();

        // Old room nights
        for ($i = 0; $i < $preview['nights_used']; $i++) {
            $nightDate = $checkIn->copy()->addDays($i);
            $origNightPrice = (is_array($oldBreakdown) && isset($oldBreakdown[$i]['price']))
                ? (float) $oldBreakdown[$i]['price']
                : $preview['old_price_per_night'];

            $breakdown[] = [
                'date' => $nightDate->toDateString(),
                'day_of_week' => $nightDate->format('l'),
                'night' => $i + 1,
                'price' => $origNightPrice,
                'room' => $oldRoom->id,
                'tier' => $this->getOldTier($booking),
            ];
        }

        // New room nights — always use new price for downgrades (cheaper room) or if chargeDifference is true
        $isDowngrade = $preview['price_difference'] < 0;
        $applyNewPrice = $chargeDifference || $isDowngrade;
        $appliedNewPrice = $applyNewPrice 
            ? ($preview['remaining_nights'] > 0 ? round($preview['cost_new_room'] / $preview['remaining_nights'], 2) : $preview['new_price_per_night'])
            : $preview['old_price_per_night'];

        for ($i = 0; $i < $preview['remaining_nights']; $i++) {
            $nightDate = $checkIn->copy()->addDays($preview['nights_used'] + $i);
            $breakdown[] = [
                'date' => $nightDate->toDateString(),
                'day_of_week' => $nightDate->format('l'),
                'night' => $preview['nights_used'] + $i + 1,
                'price' => $appliedNewPrice,
                'room' => $newRoom->id,
                'tier' => $applyNewPrice ? $tier : $this->getOldTier($booking),
            ];
        }

        // Preserve metadata from old breakdown
        if (is_array($oldBreakdown)) {
            $breakdown['tier_applied'] = $tier;
            $breakdown['breakfast_total'] = $preview['breakfast_total'];
            if (isset($oldBreakdown['periods'])) {
                $breakdown['periods'] = $oldBreakdown['periods'];
            }
            foreach (['kost_tier_applied', 'kost_original_rate', 'kost_effective_rate'] as $k) {
                if (isset($oldBreakdown[$k])) {
                    $breakdown[$k] = $oldBreakdown[$k];
                }
            }
        }

        return $breakdown;
    }
}
