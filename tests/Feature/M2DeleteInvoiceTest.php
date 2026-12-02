<?php

namespace Tests\Feature;

use App\Enums\BillingType;
use App\Enums\InvoiceLineType;
use App\Enums\ReadingType;
use App\Livewire\M2\DashboardRoom;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\PropertyUtility;
use App\Models\UtilityUsage;
use Livewire\Livewire;

/**
 * 2026-12-02, the owner: delete a mistaken invoice from /m2's room history
 * (/m2/dashboard/rooms/{unit}). The invoice is soft-deleted but its lines are
 * removed for real: a line holds its meter reading (invoice_lines.utility_usage_id
 * is unique), so a kept line would leave the reading "already billed" forever.
 * An invoice with money on it is never deleted: the payments would vanish from totals.
 */
class M2DeleteInvoiceTest extends M2TestCase
{
    public function test_an_unpaid_invoice_is_deleted_and_its_meter_reading_is_free_again(): void
    {
        $landlord = $this->landlord();
        $property = $this->property($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $invoice = $this->invoice($rental, 'INV-DEL-1', 300);
        $rental->update(['next_invoice_date' => $invoice->period_end->copy()->addDay()]);

        $utility = PropertyUtility::create([
            'property_id' => $property->id, 'landlord_id' => $landlord->id, 'name' => 'Electricity',
            'billing_type' => BillingType::Metered, 'rate' => 0.15, 'unit_of_measure' => 'kWh',
        ]);
        $usage = UtilityUsage::create([
            'unit_id' => $rental->unit_id, 'property_utility_id' => $utility->id, 'landlord_id' => $landlord->id,
            'reading_type' => ReadingType::Actual->value, 'reading_date' => now()->toDateString(), 'recorded_by_id' => $landlord->id,
            'old_reading' => 100, 'new_reading' => 150, 'amount_used' => 50,
        ]);
        InvoiceLine::create([
            'invoice_id' => $invoice->id, 'line_type' => InvoiceLineType::Utility, 'utility_usage_id' => $usage->id,
            'description' => 'Electricity usage', 'quantity' => 50, 'unit_price' => 0.15, 'amount' => 7.5,
        ]);

        $this->signIn($landlord, $property);
        Livewire::test(DashboardRoom::class, ['unit' => $rental->unit])
            ->assertSeeHtml('id="m2-hist-delete-'.$invoice->id.'"')
            ->call('deleteInvoice', $invoice->id)
            ->assertDontSee('INV-DEL-1');

        $this->assertSoftDeleted('invoices', ['id' => $invoice->id]);
        $this->assertFalse($usage->fresh()->invoiceLine()->exists());
        $this->assertSame($invoice->period_start->toDateString(), $rental->fresh()->next_invoice_date->toDateString());
    }

    public function test_an_invoice_with_money_on_it_cannot_be_deleted(): void
    {
        $landlord = $this->landlord();
        $property = $this->property($landlord);
        $rental = $this->rental($landlord, $property, 'A-1', 'Dara');
        $invoice = $this->invoice($rental, 'INV-PAID-1', 300);
        $invoice->recordPayment(['amount' => 100, 'currency' => 'USD', 'recorded_by_id' => $landlord->id]);

        $this->signIn($landlord, $property);
        Livewire::test(DashboardRoom::class, ['unit' => $rental->unit])
            ->assertDontSeeHtml('id="m2-hist-delete-'.$invoice->id.'"')
            ->call('deleteInvoice', $invoice->id);

        $this->assertNotSoftDeleted('invoices', ['id' => $invoice->id]);
    }

    public function test_another_rooms_invoice_cannot_be_deleted_from_this_room(): void
    {
        $landlord = $this->landlord();
        $property = $this->property($landlord);
        $here = $this->rental($landlord, $property, 'A-1', 'Dara');
        $there = $this->rental($landlord, $property, 'A-2', 'Sokha');
        $invoice = $this->invoice($there, 'INV-OTHER-1', 300);

        $this->signIn($landlord, $property);
        Livewire::test(DashboardRoom::class, ['unit' => $here->unit])
            ->call('deleteInvoice', $invoice->id)
            ->assertNotFound();

        $this->assertNotNull(Invoice::find($invoice->id));
    }
}
