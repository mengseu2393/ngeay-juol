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
use Livewire\Livewire;

/**
 * Booking money is a refundable deposit paid BEFORE a rental exists (so it can't live on
 * rentals.security_deposit). Version 1, as the owner described it: rent $200, booking $50 paid
 * early; the first invoice shows rent 200 + booking deposit 50 = 250 with the 50 already paid
 * (200 left to pay); the 50 goes back at the end unless the owner keeps some with a written reason.
 * The whole feature is a per-property switch.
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

    private function book(array $with = []): void
    {
        [$landlord, $property, $unit] = $this->vacantRoom();
        $this->signIn($landlord, $property);
        Livewire::test(BookingScreen::class, ['unit' => $unit])
            ->set('guestName', 'Dara')->set('guestPhone', '012 345 678')->set('amount', '50')
            ->call('save')->assertHasNoErrors();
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
        $this->assertSame(BookingStatus::Held, $booking->status);
        $this->assertSame('50.00', $booking->amount);
        $this->assertSame('200000', (string) (int) $booking->amount_khr);
    }

    public function test_moving_in_makes_the_booking_part_of_the_first_invoice_already_paid(): void
    {
        $this->book();
        $unit = Booking::sole()->unit;

        Livewire::test(AddTenant::class, ['unit' => $unit])
            ->assertSet('occupantName', 'Dara')
            ->set('monthlyRent', '200')
            ->call('submit')->assertHasNoErrors();

        $rental = Rental::where('unit_id', $unit->id)->where('status', RentalStatus::Active)->sole();
        $this->assertSame('50.00', $rental->security_deposit);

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

    public function test_cancelling_before_move_in_refunds_the_rest(): void
    {
        $this->book();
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
        Livewire::test(AddTenant::class, ['unit' => $unit])->set('monthlyRent', '200')->call('submit');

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
        $this->book();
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
}
