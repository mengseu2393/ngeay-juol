<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\RentalStatus;
use App\Enums\UnitStatus;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Models\Unit;
use App\Models\User;
use App\Support\ActiveProperty;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * WHY: invoices no longer carry a due date (owner decision: whole-house and room-rental
 * invoices alike). Before, an unpaid invoice turned Overdue once its due date passed —
 * and a tenancy entered late got a due date before its own issue date, so it was
 * "overdue the moment it existed". With no due date there is nothing to be late for:
 * an unpaid invoice is Pending (or Partial once something is paid), never Overdue, and a
 * $0 invoice is simply settled. This pins that the move-in invoice is created with no
 * due date and that no amount of elapsed time flips it.
 */
class InvoiceHasNoDueDateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Carbon::setTestNow('2026-11-08 10:00:00');
    }

    protected function tearDown(): void
    {
        ActiveProperty::clear();
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_a_move_in_invoice_has_no_due_date_and_is_pending(): void
    {
        $invoice = $this->moveIn(rent: 40, startDate: '2026-11-01');

        $this->assertNull($invoice->due_date);
        $this->assertSame(InvoiceStatus::Pending, $invoice->payment_status);
    }

    public function test_an_unpaid_invoice_never_goes_overdue_however_long_it_waits(): void
    {
        $invoice = $this->moveIn(rent: 40, startDate: '2026-11-01');

        Carbon::setTestNow('2027-11-08 10:00:00');
        $invoice->recalculateFromLedger();

        $this->assertSame(InvoiceStatus::Pending, $invoice->refresh()->payment_status);
    }

    public function test_a_zero_total_invoice_is_settled(): void
    {
        $invoice = $this->moveIn(rent: 0, startDate: '2026-11-01');

        $this->assertSame(0.0, (float) $invoice->amount_due);
        $this->assertSame(InvoiceStatus::Paid, $invoice->payment_status);

        Carbon::setTestNow('2026-12-31 10:00:00');
        $invoice->recalculateFromLedger();

        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->payment_status);
    }

    public function test_overdue_is_not_a_status_a_user_can_pick(): void
    {
        $this->assertArrayNotHasKey(InvoiceStatus::Overdue->value, InvoiceStatus::options());
    }

    private function moveIn(float $rent, string $startDate): Invoice
    {
        $landlord = User::create([
            'name' => 'Landlord User',
            'email' => 'landlord-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
        ]);
        $landlord->assignRole('landlord');
        $this->actingAs($landlord);

        $property = Property::create([
            'landlord_id' => $landlord->id,
            'name' => 'Riverside Residences',
        ]);

        PropertySetting::create([
            'property_id' => $property->id,
            'currency' => 'USD',
            'invoice_prefix' => 'INV',
            'create_invoice_on_move_in' => true,
        ]);

        $unit = Unit::create([
            'property_id' => $property->id,
            'landlord_id' => $landlord->id,
            'room_number' => '101',
            'room_type' => 'Standard',
            'status' => UnitStatus::Available,
            'rent_amount' => $rent,
            'rent_currency' => 'USD',
        ]);

        $tenant = User::create([
            'name' => 'Sok Dara',
            'username' => 'tenant-'.uniqid(),
            'password' => bcrypt('password'),
        ]);
        $tenant->assignRole('tenant');

        $rental = Rental::create([
            'property_id' => $property->id,
            'landlord_id' => $landlord->id,
            'tenant_id' => $tenant->id,
            'unit_id' => $unit->id,
            'occupant_name' => 'Sok Dara',
            'monthly_rent' => $rent,
            'monthly_rent_currency' => 'USD',
            'status' => RentalStatus::Active,
            'start_date' => $startDate,
        ]);

        return Invoice::withoutGlobalScopes()->where('rental_id', $rental->id)->firstOrFail();
    }
}
