<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\RentalStatus;
use App\Enums\UnitStatus;
use App\Livewire\M2\AddTenant;
use App\Livewire\M2\Booking as BookingScreen;
use App\Livewire\M2\Room;
use App\Models\Booking;
use App\Models\Invoice;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Services\BookingService;
use App\Services\EndTenancyService;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * Booking money is a refundable deposit paid BEFORE a rental exists (so it can't live on
 * rentals.security_deposit). Version 1, as the owner described it: rent $200, booking $50 paid
 * early; the first invoice shows rent 200 + booking deposit 50 = 250 with the 50 already paid
 * (200 left to pay); the 50 goes back at the end unless the owner keeps some with a written reason.
 * The whole feature is a per-property switch.
 *
 * 2026-12-02, the owner: booking an empty room must create the tenant (no second form with
 * the same name), and a tenant already in can still add the holding deposit — or the landlord
 * waives it — once per tenant, from a row next to the room's services.
 */
class M2BookingTest extends M2TestCase
{
    private function vacantRoom(bool $enabled = true): array
    {
        $landlord = $this->landlord();
        $property = $this->property($landlord);
        $old = $this->rental($landlord, $property, 'A-1', 'Old tenant');
        $old->update(['status' => RentalStatus::Vacated]);
        $old->unit->update(['status' => UnitStatus::Available, 'rent_amount' => 200]);
        PropertySetting::updateOrCreate(['property_id' => $property->id], [
            'booking_enabled' => $enabled,
            'create_invoice_on_move_in' => true,
            'currency' => 'USD',
        ]);

        return [$landlord, $property, $old->unit->fresh()];
    }

    /** Book the empty room on the Booking screen: Dara pays $50 and moves in. */
    private function book(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);
        Livewire::test(BookingScreen::class, ['unit' => $unit])
            ->set('guestName', 'Dara')->set('guestPhone', '012 345 678')->set('amount', '50')
            ->call('save')->assertHasNoErrors();
    }

    /** A booking held before move-in (rows made before 2026-12-02 still look like this). */
    private function hold(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);
        app(BookingService::class)->create($unit, ['guest_name' => 'Dara', 'guest_phone' => '012 345 678', 'amount' => 50]);
    }

    /** A room with a tenant who moved in through Add tenant, without any booking. */
    private function tenantWithoutBooking(): Rental
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);
        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->set('occupantName', 'Sokha')->set('occupantPhone', '099 111 222')->set('monthlyRent', '200')
            ->call('submit')->assertHasNoErrors();

        return Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->sole();
    }

    public function test_the_switch_hides_the_booking_button_and_screen(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom(enabled: false);
        $this->signIn($landlord, $property);

        Livewire::test(Room::class, ['unit' => $unit])->assertDontSeeHtml('id="m2-room-open-booking"');
        $this->get(route('m2.booking', $unit))->assertNotFound();

        PropertySetting::where('property_id', $property->id)->update(['booking_enabled' => true]);

        Livewire::test(Room::class, ['unit' => $unit])->assertSeeHtml('id="m2-room-open-booking"');
        $this->get(route('m2.booking', $unit))->assertOk();
    }

    public function test_a_booking_is_saved_and_one_room_has_one_open_booking(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);

        Livewire::test(BookingScreen::class, ['unit' => $unit])
            ->set('guestName', 'Dara')->set('amount', '50')->call('save')->assertHasNoErrors()
            ->set('guestName', 'Second')->set('amount', '20')->call('save');

        $this->assertSame(1, Booking::where('unit_id', $unit->id)->count());
        $booking = Booking::sole();
        $this->assertSame(BookingStatus::MovedIn, $booking->status);
        $this->assertSame('50.00', $booking->amount);
        $this->assertSame('200000', (string) (int) $booking->amount_khr);
    }

    public function test_booking_an_empty_room_moves_the_tenant_in_with_the_money_paid_on_the_first_invoice(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);

        Livewire::test(BookingScreen::class, ['unit' => $unit])
            ->set('guestName', 'Dara')->set('guestPhone', '012 345 678')->set('amount', '50')
            ->set('startDate', '2026-12-05')
            ->call('save')->assertHasNoErrors()
            ->assertSet('result.occupant_name', 'Dara')
            ->assertSeeHtml('id="m2-booking-done"');

        $rental = Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->sole();
        $this->assertSame('Dara', $rental->occupant_name);
        $this->assertSame('012 345 678', $rental->occupant_phone);
        $this->assertSame('200.00', (string) $rental->monthly_rent);
        $this->assertSame('2026-12-05', $rental->start_date->toDateString());
        $this->assertSame('50.00', $rental->security_deposit);
        $this->assertNotNull($rental->tenant_id);
        $this->assertSame(UnitStatus::Occupied, $unit->fresh()->status);

        $invoice = Invoice::where('rental_id', $rental->id)->sole();
        $this->assertEqualsWithDelta(250, (float) $invoice->amount_due, 0.001);
        $this->assertEqualsWithDelta(50, (float) $invoice->amount_paid, 0.001);
        $this->assertEqualsWithDelta(200, (float) $invoice->balance, 0.001);
        $this->assertSame(['Holding deposit'], $invoice->lines->where('billing_classification', 'security_deposit')->pluck('description')->all());

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::MovedIn, $booking->status);
        $this->assertSame($invoice->id, $booking->applied_invoice_id);
        $this->assertSame($rental->id, $booking->rental_id);

        // The slip shows the booking block.
        $this->get(route('m2.slip', $invoice))->assertOk()->assertSee('m2-slip-booking', false);
    }

    public function test_deductions_need_a_reason_and_cannot_exceed_the_money_held(): void
    {
        $this->book();
        $screen = Livewire::test(BookingScreen::class, ['unit' => Booking::sole()->unit]);

        $screen->set('deductionAmount', '10')->call('addDeduction')->assertHasErrors(['deductionReason']);
        $screen->set('deductionReason', 'Broken door')->set('deductionAmount', '60')->call('addDeduction')->assertHasErrors(['deductionAmount']);
        $screen->set('deductionAmount', '20')->call('addDeduction')->assertHasNoErrors();

        $booking = Booking::sole();
        $this->assertSame(20.0, $booking->deductionsTotal());
        $this->assertSame(30.0, $booking->refundDue());
    }

    public function test_keep_all_with_a_reason_when_the_tenant_runs_away(): void
    {
        $this->book();
        Livewire::test(BookingScreen::class, ['unit' => Booking::sole()->unit])
            ->set('deductionReason', 'Tenant ran away')
            ->call('keepAll')->assertHasNoErrors();

        $this->assertSame(0.0, Booking::sole()->refundDue());
    }

    public function test_a_held_booking_still_prefills_add_tenant(): void
    {
        $this->hold();
        Livewire::test(AddTenant::class, ['unit' => Booking::sole()->unit])
            ->assertSet('occupantName', 'Dara')->assertSet('occupantPhone', '012 345 678');
    }

    public function test_cancelling_before_move_in_refunds_the_rest(): void
    {
        $this->hold();
        Livewire::test(BookingScreen::class, ['unit' => Booking::sole()->unit])
            ->set('deductionReason', 'Cleaning')->set('deductionAmount', '15')->call('addDeduction')
            ->call('settle')->assertHasNoErrors();

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::Cancelled, $booking->status);
        $this->assertSame('35.00', $booking->refund_amount);
    }

    public function test_a_booking_is_settled_only_after_the_tenant_moves_out(): void
    {
        $this->book();
        $unit = Booking::sole()->unit;

        Livewire::test(BookingScreen::class, ['unit' => $unit])->call('settle')->assertHasErrors(['settle']);
        $this->assertSame(BookingStatus::MovedIn, Booking::sole()->status);

        Rental::where('unit_id', $unit->id)->update(['status' => RentalStatus::Vacated]);

        Livewire::test(BookingScreen::class, ['unit' => $unit])
            ->set('deductionReason', 'Broken window')->set('deductionAmount', '20')->call('addDeduction')
            ->call('settle')->assertHasNoErrors();

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::Settled, $booking->status);
        $this->assertSame('30.00', $booking->refund_amount);

        // The invoice that carried the booking now shows what was kept and why.
        $this->get(route('m2.slip', $booking->applied_invoice_id))->assertSee('Broken window');
    }

    public function test_without_a_booking_move_in_is_unchanged(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);

        Livewire::test(AddTenant::class, ['unit' => $unit])->set('occupantName', 'Walk-in')->set('monthlyRent', '200')->call('submit');

        $rental = Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->sole();
        $this->assertSame('0.00', $rental->security_deposit);
        $this->assertSame(0, Booking::count());
    }

    // ── Pay before moving in ────────────────────────────────────────────────

    public function test_first_payment_is_required_before_a_tenant_can_move_in(): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        PropertySetting::where('property_id', $property->id)->update(['require_first_month_upfront' => true]);
        $this->signIn($landlord, $property);

        // Nothing received → refused, and nothing is left behind.
        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->set('occupantName', 'Sokha')->set('monthlyRent', '200')->set('paidNow', '0')
            ->call('submit')->assertHasErrors(['paidNow'])->assertSet('step', 'details');
        $this->assertSame(0, Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->count());
        $this->assertSame(UnitStatus::Available, $unit->fresh()->status);

        // The full first bill is received → the tenant moves in and the bill is paid.
        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->set('occupantName', 'Sokha')->set('monthlyRent', '200')->set('paidNow', '200')
            ->call('submit')->assertHasNoErrors()->assertSet('step', 'done');

        $rental = Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->sole();
        $invoice = Invoice::where('rental_id', $rental->id)->sole();
        $this->assertEqualsWithDelta(0, (float) $invoice->balance, 0.001);
    }

    public function test_booking_money_counts_toward_the_first_payment(): void
    {
        $this->hold();
        $unit = Booking::sole()->unit;
        PropertySetting::where('property_id', $unit->property_id)->update(['require_first_month_upfront' => true]);

        // Rent 200 + booking deposit 50 = 250; 50 was paid early → 200 is due now, not 250.
        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->set('monthlyRent', '200')->set('paidNow', '250')
            ->call('submit')->assertHasErrors(['paidNow']);

        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->set('monthlyRent', '200')->set('paidNow', '200')
            ->call('submit')->assertHasNoErrors()->assertSet('step', 'done');

        $this->assertSame(BookingStatus::MovedIn, Booking::sole()->status);
    }

    // ── A tenant already in: add it (no name to type) or waive it, once ──────

    public function test_the_room_offers_add_and_waive_next_to_the_services_for_a_tenant_without_one(): void
    {
        $rental = $this->tenantWithoutBooking();

        Livewire::test(Room::class, ['unit' => $rental->unit])
            ->assertSeeHtml('id="m2-room-booking-missing"')
            ->assertSeeHtml('id="m2-room-waive-booking"')
            ->assertSeeHtml('id="m2-room-open-booking"');

        Livewire::test(BookingScreen::class, ['unit' => $rental->unit])
            ->assertSeeHtml('id="m2-booking-tenant"')
            ->assertDontSeeHtml('id="m2-booking-name"')
            ->assertSee('Sokha');
    }

    public function test_a_tenant_already_in_gets_the_holding_deposit_with_their_own_name(): void
    {
        $rental = $this->tenantWithoutBooking();
        $invoice = Invoice::where('rental_id', $rental->id)->sole();

        Livewire::test(BookingScreen::class, ['unit' => $rental->unit])
            ->set('amount', '40')->call('save')->assertHasNoErrors();

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::MovedIn, $booking->status);
        $this->assertSame($rental->id, $booking->rental_id);
        $this->assertSame('Sokha', $booking->guest_name);
        $this->assertSame('099 111 222', $booking->guest_phone);
        $this->assertSame('40.00', $booking->amount);
        // Kept as their deposit: the invoice already issued is not touched.
        $this->assertEqualsWithDelta((float) $invoice->amount_paid, (float) $invoice->fresh()->amount_paid, 0.001);

        // Once per tenant.
        Livewire::test(BookingScreen::class, ['unit' => $rental->unit])
            ->set('amount', '10')->call('save');
        $this->assertSame(1, Booking::count());
        $this->expectException(ValidationException::class);
        app(BookingService::class)->createForTenant($rental, ['amount' => 10]);
    }

    public function test_waiving_is_the_tenants_one_booking(): void
    {
        $rental = $this->tenantWithoutBooking();

        Livewire::test(Room::class, ['unit' => $rental->unit])->call('waiveBooking')
            ->assertDontSeeHtml('id="m2-room-waive-booking"')
            ->assertSee(__('Waived'));

        $booking = Booking::sole();
        $this->assertSame(BookingStatus::Waived, $booking->status);
        $this->assertSame($rental->id, $booking->rental_id);
        $this->assertSame('0.00', $booking->amount);

        // Nothing more can be added for this tenant.
        Livewire::test(BookingScreen::class, ['unit' => $rental->unit])
            ->assertSeeHtml('id="m2-booking-waived"')
            ->assertDontSeeHtml('id="m2-booking-form"');
        Livewire::test(Room::class, ['unit' => $rental->unit])->call('waiveBooking');
        $this->assertSame(1, Booking::count());
    }

    public function test_the_next_tenant_of_the_room_gets_their_own_booking(): void
    {
        $rental = $this->tenantWithoutBooking();
        app(BookingService::class)->waive($rental);
        $rental->update(['status' => RentalStatus::Vacated]);
        $rental->unit->update(['status' => UnitStatus::Available]);

        Livewire::test(BookingScreen::class, ['unit' => $rental->unit->fresh()])
            ->assertSeeHtml('id="m2-booking-name"')
            ->set('guestName', 'Vanna')->set('amount', '30')->call('save')->assertHasNoErrors();

        $this->assertSame(2, Booking::count());
        $this->assertSame('Vanna', Rental::where('status', RentalStatus::Active)->sole()->occupant_name);
    }

    /**
     * Bug found 2026-12-06: a holding deposit added for a tenant already in stays open
     * (MovedIn, never applied to an invoice) until it is settled after move-out. The next
     * tenant's first invoice picked up the room's open booking without checking whose it
     * was, so the old tenant's money was recorded as the new tenant's payment and the
     * booking moved over to them.
     */
    public function test_the_previous_tenants_booking_is_never_paid_onto_the_next_tenants_first_invoice(): void
    {
        $old = $this->tenantWithoutBooking();
        Livewire::test(BookingScreen::class, ['unit' => $old->unit])
            ->set('amount', '40')->call('save')->assertHasNoErrors();
        app(EndTenancyService::class)->end($old->unit, now()->toDateString(), RentalStatus::Vacated);

        Livewire::test(AddTenant::class, ['unit' => $old->unit->fresh()])
            ->set('occupantName', 'Vanna')->set('occupantPhone', '088 222 333')
            ->set('monthlyRent', '200')->set('securityDeposit', '100')
            ->call('submit')->assertHasNoErrors();

        $next = Rental::where('unit_id', $old->unit_id)->where('status', RentalStatus::Active)->sole();
        $invoice = Invoice::where('rental_id', $next->id)->sole();
        $this->assertEqualsWithDelta(0, (float) $invoice->amount_paid, 0.001);
        $this->assertFalse($invoice->payments()->exists());

        // Still the old tenant's, waiting to be settled.
        $booking = Booking::sole();
        $this->assertSame($old->id, $booking->rental_id);
        $this->assertNull($booking->applied_invoice_id);
        $this->assertSame(BookingStatus::MovedIn, $booking->status);
    }
}
