<?php

namespace Tests\Feature;

use App\Enums\BillingType;
use App\Enums\FirstMonthBillingMode;
use App\Enums\InvoiceLineType;
use App\Enums\InvoiceStatus;
use App\Enums\RentalStatus;
use App\Livewire\M2\CreateInvoice;
use App\Models\Invoice;
use App\Models\Property;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Models\User;
use App\Services\DeleteInvoiceService;
use Carbon\Carbon;
use Livewire\Livewire;

/**
 * /m2's per-room "Create invoice" (the Room screen's button). The billing maths
 * — period, proration, readings, charge rules, duplicate guard, the
 * transaction — is Concerns\BuildsMonthlyBilling's and has its own tests; pinned
 * here is that it bills exactly this room's tenancy, refuses to double-bill,
 * and can't be pointed at another landlord's tenancy.
 */
class M2CreateInvoiceTest extends M2TestCase
{
    public function test_the_room_offers_the_button_only_when_there_is_a_tenant(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $let = $this->rental($landlord, $property, 'A-1', 'Dara')->unit;
        $empty = $this->rental($landlord, $property, 'A-2', 'Sokha')->unit;
        $empty->activeRental->update(['status' => RentalStatus::Vacated]);

        $this->signIn($landlord, $property);

        $this->get(route('m2.room', $let))->assertSee('id="m2-room-create-invoice"', false)->assertSee(route('m2.invoice.create', $let), false);
        $this->get(route('m2.room', $empty->fresh()))->assertDontSee('id="m2-room-create-invoice"', false);
    }

    public function test_it_opens_on_this_rooms_tenancy_only(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $mine = $this->rental($landlord, $property, 'A-1', 'Dara');
        $this->rental($landlord, $property, 'A-2', 'Sokha');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit])
            ->assertSet('step', 'reading')
            ->assertSet('manualMode', true)
            ->assertCount('rooms', 1)
            ->assertSet('rooms.0.rental_id', $mine->id)
            ->assertSee('Dara')
            ->assertDontSee('Sokha');
    }

    public function test_it_creates_one_invoice_for_the_room_and_links_to_its_slip(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $mine = $this->rental($landlord, $property, 'A-1', 'Dara');
        $neighbour = $this->rental($landlord, $property, 'A-2', 'Sokha');

        $this->signIn($landlord, $property);

        $component = Livewire::test(CreateInvoice::class, ['unit' => $mine->unit])
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('openCreateConfirmation')
            ->assertSet('showCreateConfirmation', true)
            ->call('createInvoices')
            ->assertSet('step', 'result')
            ->assertSet('resultSummary.created', 1)
            ->assertSeeHtml('id="m2-invoice-open-slip"')
            // a made invoice is a big moment: the result card triggers the full-screen check
            ->assertSeeHtml('data-m2-feedback="big"');

        $invoice = Invoice::where('rental_id', $mine->id)->sole();
        $component->assertSee(route('m2.slip', $invoice), false);
        $this->assertTrue($invoice->lines()->exists());
        $this->assertSame(0, Invoice::where('rental_id', $neighbour->id)->count());
    }

    public function test_it_will_not_create_before_every_reading_is_in(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $mine = $this->rental($landlord, $property, 'A-1', 'Dara');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit])
            ->assertSeeHtml('id="m2-invoice-create"')
            ->call('openCreateConfirmation')
            ->assertSet('showCreateConfirmation', false)
            ->call('createInvoices')
            ->assertSet('step', 'reading');

        $this->assertSame(0, Invoice::count());
    }

    public function test_a_second_invoice_for_the_same_period_is_never_created(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $mine = $this->rental($landlord, $property, 'A-1', 'Dara');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit])
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        // Billing resumes the day after the last invoice's period, which is still in the future of
        // today's billing date — an empty period is blocked, never billed a second time.
        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit->fresh()])
            ->assertSee(__('Period start cannot be after period end'))
            ->call('openCreateConfirmation')
            ->assertSet('showCreateConfirmation', false)
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 0);

        $this->assertSame(1, Invoice::where('rental_id', $mine->id)->count());
    }

    /**
     * Bug found 2026-12-06: the duplicate guard read invoices with withoutGlobalScopes(),
     * which also drops SoftDeletes' scope, so a deleted invoice still blocked its own
     * period. Deleting a wrong bill (/m2 room history) offers that same period again,
     * so re-billing it must work: a deleted invoice is not a duplicate.
     */
    public function test_a_deleted_invoice_does_not_block_billing_its_period_again(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $mine = $this->rental($landlord, $property, 'A-1', 'Dara');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit])
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        $first = Invoice::where('rental_id', $mine->id)->sole();
        app(DeleteInvoiceService::class)->delete($first);

        Livewire::test(CreateInvoice::class, ['unit' => $mine->unit->fresh()])
            ->assertSet('rooms.0.period_start', $first->period_start->toDateString())
            ->assertSet('rooms.0.period_end', $first->period_end->toDateString())
            ->assertDontSee(__('Duplicate invoice found for this period'))
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        $again = Invoice::where('rental_id', $mine->id)->sole();
        $this->assertNotSame($first->id, $again->id);
        $this->assertSame($first->period_start->toDateString(), $again->period_start->toDateString());
    }

    /**
     * The owner's case (2026-11-30): moved in 15 Nov, the move-in bill covered a whole
     * month (15 Nov → 14 Dec), and the landlord bills every room on the 1st. The 1 Jan
     * bill is only the days 15 Dec → 1 Jan; the rent comes from the saved rental, not
     * from the client-writable $rooms.
     */
    public function test_after_the_move_in_month_the_bill_is_priced_by_its_days(): void
    {
        Carbon::setTestNow('2027-01-01 09:00:00');

        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $rental->update(['start_date' => '2026-11-15', 'monthly_rent' => 30]);
        $this->moveInBill($rental, '2026-11-15', '2026-12-14');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $rental->unit])
            ->assertSet('rooms.0.period_start', '2026-12-15')
            ->assertSet('rooms.0.period_end', '2027-01-01')
            ->assertSet('rooms.0.rent', 17.42)
            ->set('rooms.0.rent', 1)
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        $this->assertSame(17.42, $this->rentLine($rental, '2026-12-15'));
    }

    /** A whole month is the full rent; a forgotten month adds a rent instead of being lost. */
    public function test_a_whole_month_is_the_full_rent_and_a_missed_month_is_billed(): void
    {
        Carbon::setTestNow('2027-03-01 09:00:00');

        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $rental->update(['start_date' => '2026-11-15', 'monthly_rent' => 30]);
        $this->moveInBill($rental, '2026-12-15', '2027-01-01');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $rental->unit])
            ->assertSet('rooms.0.rent', 60.0) // 2 Jan → 1 Mar: February was never billed
            ->set('issueDate', '2027-02-01')
            ->assertSet('rooms.0.period_end', '2027-02-01')
            ->assertSet('rooms.0.rent', 30.0)
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        $this->assertSame(30.0, $this->rentLine($rental, '2027-01-02'));
    }

    /** With no bill at move-in, the first bill counts from the move-in day to the bill date. */
    public function test_the_first_bill_without_a_move_in_bill_counts_from_the_move_in_day(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');

        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $rental->update(['start_date' => '2026-11-15', 'monthly_rent' => 30]);

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $rental->unit])
            ->assertSet('rooms.0.is_first_invoice', true)
            ->assertSet('rooms.0.rent', 16.0) // 15 → 30 Nov, $1 a day
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1);

        $this->assertSame(16.0, $this->rentLine($rental, '2026-11-15'));
    }

    /**
     * "Other charges" (owner, 2026-11-30): optional one-off lines on this invoice only —
     * one added (a repair), one taken off (a discount, saved as a negative line).
     */
    public function test_other_charges_add_and_take_off_on_this_invoice_only(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');

        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $rental->update(['start_date' => '2026-11-15', 'monthly_rent' => 30]);

        $this->signIn($landlord, $property);

        $component = Livewire::test(CreateInvoice::class, ['unit' => $rental->unit])
            ->set('rooms.0.utilities.0.new_reading', '0')
            ->call('addExtra', 'repair')
            ->set('extras.0.label', 'Fix door')
            ->set('extras.0.amount', '10')
            ->call('addExtra', 'discount')
            ->assertSet('extras.1.label', __('Discount'))
            ->assertSet('extras.1.sign', 'off')
            ->set('extras.1.amount', '5')
            ->assertSee('− $5.00')
            ->assertSeeHtml('id="m2-invoice-total">$21.00<') // 16 rent + 10 − 5
            ->call('openCreateConfirmation')
            ->assertHasNoErrors()
            ->assertSet('showCreateConfirmation', true)
            ->call('createInvoices')
            ->assertSet('resultSummary.created', 1)
            ->assertSet('extras', []);

        $invoice = Invoice::where('rental_id', $rental->id)->sole();
        $extra = $invoice->lines()->where('line_type', InvoiceLineType::AdHoc)->orderBy('id')->get();
        $this->assertSame(['Fix door', __('Discount')], $extra->pluck('description')->all());
        $this->assertSame([10.0, -5.0], $extra->map(fn ($line) => (float) $line->amount)->all());
        $this->assertSame(['fee', 'discount'], $extra->pluck('billing_classification')->all());
        $this->assertSame(21.0, (float) $invoice->fresh()->amount_due);
    }

    public function test_an_other_charge_needs_a_name_and_an_amount_and_cannot_take_off_more_than_the_bill(): void
    {
        Carbon::setTestNow('2026-11-30 09:00:00');

        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $rental->update(['start_date' => '2026-11-15', 'monthly_rent' => 30]);

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $rental->unit])
            ->set('rooms.0.utilities.0.new_reading', '0')
            ->call('addExtra')
            ->call('openCreateConfirmation')
            ->assertHasErrors(['extras.0.label' => 'required', 'extras.0.amount' => 'required'])
            ->assertSet('showCreateConfirmation', false)
            ->set('extras.0.label', 'Discount')
            ->set('extras.0.sign', 'off')
            ->set('extras.0.amount', '20') // the bill is only $16
            ->call('createInvoices')
            ->assertHasErrors('extras')
            ->assertSee(__('You cannot take off more than the bill.'))
            ->call('removeExtra', 0)
            ->assertSet('extras', [])
            ->call('createInvoices')
            ->assertHasNoErrors()
            ->assertSet('resultSummary.created', 1);

        $invoice = Invoice::where('rental_id', $rental->id)->sole();
        $this->assertFalse($invoice->lines()->where('line_type', InvoiceLineType::AdHoc)->exists());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function moveInBill(Rental $rental, string $start, string $end): Invoice
    {
        return Invoice::create([
            'rental_id' => $rental->id,
            'property_id' => $rental->property_id,
            'landlord_id' => $rental->landlord_id,
            'tenant_id' => $rental->tenant_id,
            'invoice_number' => 'MOVE-'.$rental->id.'-'.$start,
            'amount_due' => 30,
            'period_start' => $start,
            'period_end' => $end,
            'issue_date' => $start,
            'payment_status' => InvoiceStatus::Paid,
        ]);
    }

    private function rentLine(Rental $rental, string $periodStart): float
    {
        $invoice = Invoice::where('rental_id', $rental->id)->whereDate('period_start', $periodStart)->sole();

        return (float) $invoice->lines()->where('line_type', InvoiceLineType::Rent)->sole()->amount;
    }

    /**
     * /m2 has no "Monthly billing" switch (owner, 2026-12-01): a property whose
     * monthly_billing_enabled is off (set in /app) is still billable here.
     */
    public function test_a_vacant_room_says_so_and_billing_off_does_not_block_m2(): void
    {
        $landlord = $this->landlord();
        $property = $this->billingProperty($landlord);
        $vacant = $this->rental($landlord, $property, 'A-1', 'Dara');
        $vacant->update(['status' => RentalStatus::Vacated]);
        $off = $this->billingProperty($landlord, 'Billing off', enabled: false);
        $offRental = $this->rental($landlord, $off, 'B-1', 'Bopha');

        $this->signIn($landlord, $property);

        Livewire::test(CreateInvoice::class, ['unit' => $vacant->unit->fresh()])->assertSet('step', 'vacant')->assertSeeHtml('id="m2-invoice-vacant"');
        Livewire::test(CreateInvoice::class, ['unit' => $offRental->unit])->assertSet('step', 'reading')->assertDontSeeHtml('id="m2-invoice-blocked"');
    }

    public function test_another_landlords_room_is_not_found_and_a_tampered_rental_is_refused(): void
    {
        $mine = $this->landlord();
        $property = $this->billingProperty($mine);
        $own = $this->rental($mine, $property, 'A-1', 'Dara');

        $stranger = $this->landlord();
        $foreign = $this->rental($stranger, $this->billingProperty($stranger, 'Theirs'), 'Z-1', 'Zed');

        $this->signIn($mine, $property);

        $this->get(route('m2.invoice.create', $foreign->unit_id))->assertNotFound();

        Livewire::test(CreateInvoice::class, ['unit' => $own->unit])
            ->set('rooms.0.rental_id', $foreign->id)
            ->set('rooms.0.utilities.0.new_reading', '150')
            ->call('createInvoices')
            ->assertForbidden();

        $this->assertSame(0, Invoice::count());
    }

    protected function billingProperty(User $landlord, string $name = 'Billing Property', bool $enabled = true): Property
    {
        $property = $this->property($landlord, $name);

        PropertySetting::create([
            'property_id' => $property->id,
            'currency' => 'USD',
            'invoice_prefix' => 'INV',
            'monthly_billing_enabled' => $enabled,
            'invoice_due_days' => 7,
            'due_day_of_month' => 7,
            'first_month_billing_mode' => FirstMonthBillingMode::Prorated,
        ]);

        $this->utility($property, 'Electricity', BillingType::Metered, 0.25);

        return $property;
    }
}
