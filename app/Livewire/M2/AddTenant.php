<?php

namespace App\Livewire\M2;

use App\Enums\BookingStatus;
use App\Enums\UnitStatus;
use App\Livewire\Mobile\AddTenant as MobileAddTenant;
use App\Models\Invoice;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Models\Unit;
use App\Services\BookingService;
use App\Services\MeterUtilities;
use App\Support\Money;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;

/**
 * /m2/rooms/{unit}/tenant — the vacant Room screen's "Add tenant" button. Same
 * form, rules and tenancy creation as /m's AddTenant (StartsTenancy); only the
 * screen is /m2's.
 */
#[Layout('m2.layout')]
class AddTenant extends MobileAddTenant
{
    public function mount(Unit $unit): void
    {
        parent::mount($unit);

        // The tenant who booked this room: their name and phone are already known.
        $booking = app(BookingService::class)->openFor($unit);
        if ($booking && $booking->status === BookingStatus::Held) {
            $this->occupantName = $booking->guest_name;
            $this->occupantPhone = (string) $booking->guest_phone;
        }
    }

    /** Money the landlord has in hand now — asked only when the property wants the first payment before move-in. */
    public string $paidNow = '';

    private function requiresFirstPayment(?Unit $unit = null): bool
    {
        $propertyId = $unit?->property_id ?? Unit::query()->whereKey($this->unitId)->value('property_id');

        return (bool) PropertySetting::where('property_id', $propertyId)->value('require_first_month_upfront');
    }

    /**
     * "First month paid before move-in": the tenancy only starts once the money for the first
     * bill is in. The rule is checked on the real first invoice (rent, deposit, booking money
     * already paid…), so it is exact; if the money is short the whole move-in is undone.
     */
    public function submit(): void
    {
        if (! $this->requiresFirstPayment()) {
            parent::submit();

            return;
        }

        $this->validate(['paidNow' => 'required|numeric|min:0|max:999999999'], attributes: ['paidNow' => __('Money received now')]);

        DB::beginTransaction();

        try {
            parent::submit();

            if ($this->step !== 'done') { // the form had an error; nothing was created
                DB::rollBack();

                return;
            }

            $invoice = Invoice::query()->where('rental_id', $this->result['rental_id'])->orderBy('id')->first();

            if (! $invoice) {
                $this->undoMoveIn(__('Turn on "Invoice on move-in" in Rent & move-in to collect the first payment.'));

                return;
            }

            $due = round((float) $invoice->balance, 2);
            $received = round((float) $this->paidNow, 2);

            if ($received + 0.004 < $due) {
                $this->undoMoveIn(__('The first payment is :amount. Collect it before the tenant moves in.', ['amount' => Money::formatForRecord($due, $invoice)]));

                return;
            }
            if ($received > $due + 0.004) {
                $this->undoMoveIn(__('The first payment is only :amount. Enter that amount.', ['amount' => Money::formatForRecord($due, $invoice)]));

                return;
            }

            if ($due > 0) {
                $invoice->recordPayment([
                    'amount' => $due,
                    'currency' => Money::forRecord($invoice),
                    'note' => 'Paid before move-in',
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }
    }

    private function undoMoveIn(string $message): void
    {
        DB::rollBack();
        $this->step = 'details';
        $this->result = null;
        $this->addError('paidNow', $message);
    }

    public function render()
    {
        $unit = Unit::query()->with(['property', 'activeRental'])->findOrFail($this->unitId);
        $available = $unit->status === UnitStatus::Available && ! $unit->activeRental
            && Auth::user()?->can('create', Rental::class);

        return view('livewire.m2.add-tenant', [
            'unit' => $unit,
            'available' => $available,
            'requiresFirstPayment' => $this->requiresFirstPayment($unit),
            'meteredUtilities' => $available && $this->step === 'details' ? MeterUtilities::forUnit($unit) : collect(),
        ])->title(__('Add tenant'));
    }
}
