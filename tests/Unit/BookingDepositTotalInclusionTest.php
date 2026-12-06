<?php

namespace Tests\Unit;

use App\Http\Controllers\BookingController;
use App\Models\Booking;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BookingAuditService;
use App\Services\BookingPriceService;
use App\Services\BookingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

class BookingDepositTotalInclusionTest extends TestCase
{
    use DatabaseTransactions;

    protected function makeMonthlyRoom(): array
    {
        $hotel = Hotel::first() ?? Hotel::create(['name' => 'Test Hotel', 'is_active' => true]);
        app(\Spatie\Permission\PermissionRegistrar::class)->setPermissionsTeamId($hotel->id);
        $user = User::get()->first(fn ($u) => $u->can('bookings.edit')) ?? User::first();
        $guest = Guest::first() ?? Guest::create([
            'hotel_id' => $hotel->id,
            'name' => 'Kost Deposit Guest',
            'phone' => '08123456780',
        ]);
        $roomType = RoomType::where('hotel_id', $hotel->id)->first() ?? RoomType::first();

        $room = Room::create([
            'hotel_id' => $hotel->id,
            'room_number' => 'DEP-510-' . rand(100, 999),
            'room_type_id' => $roomType->id,
            'floor' => 5,
            'price_public' => 250000,
            'price_kos' => 2000000,
            'is_kos' => true,
            'status' => 'Available',
        ]);

        if ($user) {
            \Spatie\Permission\Models\Permission::firstOrCreate(['name' => 'bookings.edit', 'guard_name' => 'web']);
            if (!$user->can('bookings.edit')) {
                $user->givePermissionTo('bookings.edit');
            }
            $this->actingAs($user);
        }
        session(['active_hotel_id' => $hotel->id]);

        return compact('hotel', 'user', 'guest', 'roomType', 'room');
    }

    public function test_create_booking_with_deposit_includes_deposit_in_grand_total_and_remaining_balance(): void
    {
        $fx = $this->makeMonthlyRoom();
        $service = app(BookingService::class);

        $booking = $service->createBooking([
            'guest_id' => $fx['guest']->id,
            'room_id' => $fx['room']->id,
            'user_id' => $fx['user']?->id ?? 1,
            'check_in' => '2026-07-01',
            'check_out' => '2026-12-31',
            'stay_type' => 'monthly',
            'manual_price' => 2000000,
            'deposit_amount' => 750000,
            'adults' => 1,
            'children' => 0,
            'source' => 'walk_in',
        ]);

        $this->assertEquals(12000000, (float) $booking->base_price);
        $this->assertEquals(750000, (float) $booking->deposit_amount);
        $this->assertEquals(12750000, (float) $booking->total_price, 'total_price must include security deposit');
        $this->assertEquals(12750000, BookingPriceService::grandTotal($booking), 'Grand Total must include security deposit');

        $bookCharge = Transaction::where('booking_id', $booking->id)->where('reference_id', 'BOOK-' . $booking->id)->first();
        $depositCharge = Transaction::where('booking_id', $booking->id)->where('reference_id', 'DEPOSIT-' . $booking->id)->first();
        $this->assertEquals(12000000, (float) $bookCharge->amount);
        $this->assertEquals(750000, (float) $depositCharge->amount);

        // Simulate 5 months rent + 750k deposit paid = 10,750,000 -> remaining must be 2,000,000 (not 1,250,000)
        Transaction::create([
            'hotel_id' => $fx['hotel']->id,
            'booking_id' => $booking->id,
            'guest_id' => $fx['guest']->id,
            'user_id' => $fx['user']?->id ?? 1,
            'type' => 'payment',
            'amount' => 10750000,
            'payment_method' => 'bank_transfer',
            'description' => 'Pembayaran 5 bulan + deposit',
            'status' => 'success',
        ]);

        $this->assertEquals(2000000, BookingPriceService::remainingBalance($booking->refresh()));

        // Audit service must report 0 total_price anomalies
        $audit = app(BookingAuditService::class)->audit($booking);
        $codes = collect($audit['anomalies'])->pluck('code')->all();
        $this->assertNotContains(BookingAuditService::ANOMALY_TOTAL_FORMULA_WRONG, $codes);
        $this->assertNotContains(BookingAuditService::ANOMALY_DEPOSIT_MISMATCH, $codes);

        // BookingController::show() must display 12,750,000 (not double-counted) and 2,000,000 remaining
        $showView = app(BookingController::class)->show($booking);
        $viewData = $showView->getData();
        $this->assertEquals(12750000, (float) $viewData['grandTotal']);
        $this->assertEquals(2000000, (float) $viewData['remainingBalance']);
    }

    public function test_update_booking_and_edit_deposit_maintain_deposit_in_grand_total(): void
    {
        $fx = $this->makeMonthlyRoom();
        $service = app(BookingService::class);
        $controller = app(BookingController::class);

        $booking = $service->createBooking([
            'guest_id' => $fx['guest']->id,
            'room_id' => $fx['room']->id,
            'user_id' => $fx['user']?->id ?? 1,
            'check_in' => '2026-07-01',
            'check_out' => '2026-12-31',
            'stay_type' => 'monthly',
            'manual_price' => 2000000,
            'deposit_amount' => 750000,
            'adults' => 1,
            'children' => 0,
            'source' => 'walk_in',
        ]);

        // Edit booking via BookingController::update() changing deposit to 500,000
        $reqUpdate = Request::create("/admin/bookings/{$booking->id}", 'PUT', [
            'guest_id' => $fx['guest']->id,
            'room_id' => $fx['room']->id,
            'check_in' => '2026-07-01',
            'check_out' => '2026-12-31',
            'adults' => 1,
            'children' => 0,
            'stay_type' => 'monthly',
            'manual_price' => 2000000,
            'deposit_amount' => 500000,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
        ]);
        $reqUpdate->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $reqUpdate);

        $controller->update($reqUpdate, $booking);
        $booking->refresh();

        $this->assertEquals(500000, (float) $booking->deposit_amount);
        $this->assertEquals(12500000, (float) $booking->total_price, 'update() must preserve deposit in total_price');
        $this->assertEquals(12500000, BookingPriceService::grandTotal($booking));

        $depositTx = Transaction::where('booking_id', $booking->id)->where('reference_id', 'DEPOSIT-' . $booking->id)->first();
        $this->assertEquals(500000, (float) $depositTx->amount);

        // Edit deposit via BookingController::editDeposit() to 900,000
        $reqEditDep = Request::create("/admin/bookings/{$booking->id}/deposit", 'PUT', [
            'deposit_amount' => '900.000',
        ]);
        $reqEditDep->headers->set('X-Requested-With', 'XMLHttpRequest');
        app()->instance('request', $reqEditDep);

        $controller->editDeposit($reqEditDep, $booking);
        $booking->refresh();

        $this->assertEquals(900000, (float) $booking->deposit_amount);
        $this->assertEquals(12900000, (float) $booking->total_price);
        $this->assertEquals(900000, (float) $depositTx->refresh()->amount);
    }

    public function test_show_auto_heals_legacy_booking_missing_deposit_without_migration_or_double_count(): void
    {
        $fx = $this->makeMonthlyRoom();

        // Booking 1: legacy booking #787 pattern missing deposit (12M instead of 12.75M) -> MUST auto-heal on show()
        $missing = Booking::create([
            'hotel_id' => $fx['hotel']->id,
            'user_id' => $fx['user']?->id ?? 1,
            'guest_id' => $fx['guest']->id,
            'room_id' => $fx['room']->id,
            'check_in' => Carbon::parse('2026-07-01 14:00:00'),
            'check_out' => Carbon::parse('2026-12-31 12:00:00'),
            'adults' => 1,
            'children' => 0,
            'base_price' => 12000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total_price' => 12000000,
            'deposit_amount' => 750000,
            'stay_type' => 'monthly',
            'tax_exempt' => false,
            'guest_type' => 'kos',
            'source' => 'walk_in',
            'is_custom' => false,
            'status' => 'checked_in',
            'payment_status' => 'partial',
            'check_out_time' => '12:00',
            'include_breakfast' => false,
        ]);

        // Booking 2: already includes deposit (12.75M) -> MUST NOT be double-counted on show()
        $alreadyValid = Booking::create([
            'hotel_id' => $fx['hotel']->id,
            'user_id' => $fx['user']?->id ?? 1,
            'guest_id' => $fx['guest']->id,
            'room_id' => $fx['room']->id,
            'check_in' => Carbon::parse('2027-01-01 14:00:00'),
            'check_out' => Carbon::parse('2027-06-30 12:00:00'),
            'adults' => 1,
            'children' => 0,
            'base_price' => 12000000,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total_price' => 12750000,
            'deposit_amount' => 750000,
            'stay_type' => 'monthly',
            'tax_exempt' => false,
            'guest_type' => 'kos',
            'source' => 'walk_in',
            'is_custom' => false,
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'check_out_time' => '12:00',
            'include_breakfast' => false,
        ]);

        $controller = app(BookingController::class);
        $showMissing = $controller->show($missing);
        $showValid = $controller->show($alreadyValid);

        $this->assertEquals(12750000, (float) $missing->refresh()->total_price);
        $this->assertEquals(12750000, (float) $showMissing->getData()['grandTotal']);
        $this->assertEquals(12750000, (float) $alreadyValid->refresh()->total_price);
        $this->assertEquals(12750000, (float) $showValid->getData()['grandTotal']);
    }
}
