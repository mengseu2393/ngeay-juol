<?php

namespace App\Livewire\M2;

use App\Enums\RentalStatus;
use App\Enums\UnitStatus;
use App\Models\Booking as BookingModel;
use App\Models\Rental;
use App\Models\Unit;
use App\Services\BookingService;
use App\Support\ActiveProperty;
use App\Support\Money;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /m2/rooms/{unit}/booking — money a tenant pays to keep the room. The landlord
 * takes it, can keep part of it with a reason (broken things, tenant ran away…),
 * and gives the rest back. The whole feature is a per-property switch.
 *
 * Empty room: saving it also moves the person in (the owner: "booking should
 * create the tenant"), and the money shows on their first invoice as paid.
 * Room with a tenant: the name is the tenant's, nothing to type; the landlord
 * adds it or waives it — once per tenant.
 */
#[Layout('m2.layout')]
class Booking extends Component
{
    public Unit $unit;

    public string $guestName = '';

    public string $guestPhone = '';

    public string $amount = '';

    public string $paidAt = '';

    /** Empty room only: the day the tenant moves in. */
    public string $startDate = '';

    public string $note = '';

    public string $deductionReason = '';

    public string $deductionAmount = '';

    /** The new tenant's login, shown once after an empty room was booked. */
    public ?array $result = null;

    public function mount(Unit $unit): void
    {
        $this->unit = $unit;

        if (ActiveProperty::id() !== $unit->property_id) {
            ActiveProperty::set($unit->property_id);
        }

        abort_unless(BookingService::enabledFor($unit->property_id) || $this->booking(), 404);

        $this->paidAt = now()->toDateString();
        $this->startDate = now()->toDateString();
    }

    private function rental(): ?Rental
    {
        return Rental::query()
            ->where('unit_id', $this->unit->getKey())
            ->where('status', RentalStatus::Active->value)
            ->latest('id')
            ->first();
    }

    /** A tenant's own booking (a waived one too); for an empty room, the one still holding money. */
    private function booking(): ?BookingModel
    {
        $rental = $this->rental();

        return $rental
            ? app(BookingService::class)->forRental($rental)
            : app(BookingService::class)->openFor($this->unit);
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

        if ($rental = $this->rental()) {
            $this->saveForTenant($rental);

            return;
        }

        $this->validate([
            'guestName' => 'required|string|max:255',
            'guestPhone' => 'nullable|string|max:50',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'paidAt' => 'required|date',
            'startDate' => 'required|date',
            'note' => 'nullable|string|max:500',
        ]);

        $unit = Unit::query()->findOrFail($this->unit->getKey());
        if ($unit->status !== UnitStatus::Available) {
            $this->addError('amount', __('This room is not available for a new tenant.'));

            return;
        }
        abort_unless(auth()->user()?->can('create', Rental::class), 403);

        $started = null;
        $done = $this->guard(function () use ($unit, &$started) {
            $started = app(BookingService::class)->createAndMoveIn($unit, [
                'guest_name' => $this->guestName,
                'guest_phone' => $this->guestPhone,
                'amount' => $this->amount,
                'paid_at' => $this->paidAt,
                'note' => $this->note,
            ], $this->startDate);
        });

        if ($done) {
            $this->result = [
                'rental_id' => $started['rental']->getKey(),
                'occupant_name' => $started['rental']->occupant_name,
                'username' => $started['account']['username'] ?? null,
                'password' => $started['account']['password'] ?? null,
            ];
            $this->reset('guestName', 'guestPhone', 'amount', 'note');
            $this->dispatch('rw-m-toast', message: __('Holding deposit saved'));
        }
    }

    private function saveForTenant(Rental $rental): void
    {
        $this->validate([
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'paidAt' => 'required|date',
            'note' => 'nullable|string|max:500',
        ]);

        $done = $this->guard(fn () => app(BookingService::class)->createForTenant($rental, [
            'amount' => $this->amount,
            'paid_at' => $this->paidAt,
            'note' => $this->note,
        ]));

        if ($done) {
            $this->reset('amount', 'note');
            $this->dispatch('rw-m-toast', message: __('Holding deposit saved'));
        }
    }

    /** The tenant moves in without a holding deposit — once, like adding one. */
    public function waive(): void
    {
        $this->authorizeWrite();
        $rental = $this->rental();
        abort_unless($rental, 404);

        if ($this->guard(fn () => app(BookingService::class)->waive($rental))) {
            session()->flash('m2-toast', __('Holding deposit waived'));
            $this->redirectRoute('m2.room', $this->unit, navigate: true);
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
        $rental = $this->rental();
        $booking = $this->booking()?->load('deductions', 'rental', 'appliedInvoice');

        return view('livewire.m2.booking', [
            'unit' => $this->unit->load('property'),
            'rental' => $rental,
            'booking' => $booking,
            'rent' => Money::format($this->unit->rent_amount, Money::forRecord($this->unit)),
            'canWrite' => (bool) auth()->user()?->can('update', $this->unit),
            'tenantLives' => $booking?->rental?->status === RentalStatus::Active,
            'currencySymbol' => Money::symbol($this->unit->rent_currency),
        ])->title(__('Holding deposit'));
    }
}
