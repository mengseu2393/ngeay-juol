<?php

namespace App\Livewire\M2;

use App\Enums\RentalStatus;
use App\Models\Booking as BookingModel;
use App\Models\Unit;
use App\Services\BookingService;
use App\Support\ActiveProperty;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /m2/rooms/{unit}/booking — money a future tenant pays to keep the room. The
 * landlord takes it, can keep part of it with a reason (broken things, tenant
 * ran away…), and gives the rest back. The same money shows on the tenant's
 * first invoice. The whole feature is a per-property switch (Billing settings).
 */
#[Layout('m2.layout')]
class Booking extends Component
{
    public Unit $unit;

    public string $guestName = '';

    public string $guestPhone = '';

    public string $amount = '';

    public string $paidAt = '';

    public string $expiresAt = '';

    public string $note = '';

    public string $deductionReason = '';

    public string $deductionAmount = '';

    public function mount(Unit $unit): void
    {
        $this->unit = $unit;

        if (ActiveProperty::id() !== $unit->property_id) {
            ActiveProperty::set($unit->property_id);
        }

        abort_unless(BookingService::enabledFor($unit->property_id) || $this->booking(), 404);

        $this->paidAt = now()->toDateString();
    }

    private function booking(): ?BookingModel
    {
        return app(BookingService::class)->openFor($this->unit);
    }

    private function authorizeWrite(): void
    {
        abort_unless(auth()->user()?->can('update', $this->unit), 403);
    }

    /** Run a service call; a refused rule shows under the field it names. */
    private function guard(callable $work): bool
    {
        try {
            $work();

            return true;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError($field, $messages[0]);
            }

            return false;
        }
    }

    public function save(): void
    {
        $this->authorizeWrite();
        $this->validate([
            'guestName' => 'required|string|max:255',
            'guestPhone' => 'nullable|string|max:50',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'paidAt' => 'required|date',
            'expiresAt' => 'nullable|date|after_or_equal:paidAt',
            'note' => 'nullable|string|max:500',
        ]);

        $done = $this->guard(fn () => app(BookingService::class)->create($this->unit, [
            'guest_name' => $this->guestName,
            'guest_phone' => $this->guestPhone,
            'amount' => $this->amount,
            'paid_at' => $this->paidAt,
            'expires_at' => $this->expiresAt,
            'note' => $this->note,
        ]));

        if ($done) {
            $this->reset('guestName', 'guestPhone', 'amount', 'expiresAt', 'note');
            $this->dispatch('rw-m-toast', message: __('Holding deposit saved'));
        }
    }

    public function addDeduction(): void
    {
        $this->authorizeWrite();
        $booking = $this->booking();
        abort_unless($booking, 404);
        $this->validate([
            'deductionReason' => 'required|string|max:255',
            'deductionAmount' => 'required|numeric|min:0.01|max:999999999',
        ]);

        if ($this->guard(fn () => app(BookingService::class)->addDeduction($booking, $this->deductionReason, $this->deductionAmount))) {
            $this->reset('deductionReason', 'deductionAmount');
            $this->dispatch('rw-m-toast', message: __('Deduction saved'));
        }
    }

    /** "Keep all": the whole money stays with the owner, with the reason written. */
    public function keepAll(): void
    {
        $this->authorizeWrite();
        $booking = $this->booking();
        abort_unless($booking, 404);
        $this->deductionAmount = (string) $booking->refundDue();
        $this->addDeduction();
    }

    public function removeDeduction(int $id): void
    {
        $this->authorizeWrite();
        $booking = $this->booking();
        abort_unless($booking, 404);
        $this->guard(fn () => app(BookingService::class)->removeDeduction($booking, $id));
    }

    public function settle(): void
    {
        $this->authorizeWrite();
        $booking = $this->booking();
        abort_unless($booking, 404);

        if ($this->guard(fn () => app(BookingService::class)->settle($booking))) {
            session()->flash('m2-toast', __('Holding deposit closed'));
            $this->redirectRoute('m2.room', $this->unit, navigate: true);
        }
    }

    public function render()
    {
        $booking = $this->booking()?->load('deductions', 'rental', 'appliedInvoice');

        return view('livewire.m2.booking', [
            'unit' => $this->unit->load('property'),
            'booking' => $booking,
            'canWrite' => (bool) auth()->user()?->can('update', $this->unit),
            'tenantLives' => $booking?->rental?->status === RentalStatus::Active,
            'currencySymbol' => Money::symbol($this->unit->rent_currency),
        ])->title(__('Holding deposit'));
    }
}
