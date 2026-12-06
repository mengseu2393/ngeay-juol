<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\RentalStatus;
use App\Models\Booking;
use App\Models\BookingDeduction;
use App\Models\Invoice;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Booking money: take it to hold a room, turn it into the tenant's deposit on
 * move-in (Version 1: paid early, shown on the first invoice as already paid),
 * and settle it — refund minus itemised deductions — at the end.
 */
class BookingService
{
    public static function enabledFor(?int $propertyId): bool
    {
        return $propertyId
            && (bool) PropertySetting::where('property_id', $propertyId)->value('booking_enabled');
    }

    /** The room's booking that is still holding money (Held, or MovedIn and not yet settled). */
    public function openFor(Unit|int $unit): ?Booking
    {
        $unitId = $unit instanceof Unit ? $unit->getKey() : $unit;

        return Booking::query()
            ->where('unit_id', $unitId)
            ->whereIn('status', [BookingStatus::Held->value, BookingStatus::MovedIn->value])
            ->latest('id')
            ->first();
    }

    /** The tenancy's own booking, whatever its state (a waived one too): a tenant gets one. */
    public function forRental(Rental|int $rental): ?Booking
    {
        return Booking::query()
            ->where('rental_id', $rental instanceof Rental ? $rental->getKey() : $rental)
            ->latest('id')
            ->first();
    }

    /**
     * Hold an empty room for someone who has not moved in yet.
     *
     * @param  array{guest_name: string, guest_phone?: ?string, amount: float|string, paid_at?: ?string, expires_at?: ?string, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function create(Unit $unit, array $data): Booking
    {
        $this->assertEnabled($unit);
        if ($unit->activeRental()->exists()) {
            throw ValidationException::withMessages(['amount' => __('This room already has a tenant.')]);
        }
        if ($this->openFor($unit)) {
            throw ValidationException::withMessages(['amount' => __('This room already has a holding deposit.')]);
        }

        return Booking::create($this->row($unit, $data['amount'], [
            'guest_name' => trim($data['guest_name']),
            'guest_phone' => trim((string) ($data['guest_phone'] ?? '')) ?: null,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'paid_at' => ($data['paid_at'] ?? null) ?: now()->toDateString(),
            'expires_at' => ($data['expires_at'] ?? null) ?: null,
            'status' => BookingStatus::Held,
        ]));
    }

    /**
     * Empty room: take the holding deposit and move the person in now, as one step. The
     * tenancy is the same as "Add tenant" makes (login account, move-in invoice); the rent
     * is the room's price and the booking money is the tenant's deposit, already paid on
     * the first invoice.
     *
     * @param  array{guest_name: string, guest_phone?: ?string, amount: float|string, paid_at?: ?string, note?: ?string}  $data
     * @return array{booking: Booking, rental: Rental, account: array}
     *
     * @throws ValidationException
     */
    public function createAndMoveIn(Unit $unit, array $data, string $startDate): array
    {
        return DB::transaction(function () use ($unit, $data, $startDate): array {
            $booking = $this->create($unit, $data);

            $started = app(StartTenancyService::class)->start(
                $unit,
                ['occupant_name' => $booking->guest_name, 'occupant_phone' => $booking->guest_phone],
                $startDate,
                (float) $unit->rent_amount,
                (float) $booking->amount,
            );

            return ['booking' => $booking->refresh()] + $started;
        });
    }

    /**
     * A tenant who is already in pays the holding deposit later. Their name comes from the
     * tenancy; the money is kept as their deposit (given back at move-out). Invoices are not changed.
     *
     * @param  array{amount: float|string, paid_at?: ?string, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function createForTenant(Rental $rental, array $data): Booking
    {
        $unit = $this->assertTenantCanBook($rental);

        return Booking::create($this->row($unit, $data['amount'], [
            'rental_id' => $rental->getKey(),
            'guest_name' => $rental->occupant_name,
            'guest_phone' => $rental->occupant_phone,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'paid_at' => ($data['paid_at'] ?? null) ?: now()->toDateString(),
            'status' => BookingStatus::MovedIn,
        ]));
    }

    /**
     * The landlord lets this tenant in without a holding deposit. Saved as the tenant's one
     * booking (amount 0, already closed), so it can't be asked for again.
     *
     * @throws ValidationException
     */
    public function waive(Rental $rental): Booking
    {
        $unit = $this->assertTenantCanBook($rental);

        return Booking::create($this->row($unit, 0, [
            'rental_id' => $rental->getKey(),
            'guest_name' => $rental->occupant_name,
            'guest_phone' => $rental->occupant_phone,
            'paid_at' => now()->toDateString(),
            'status' => BookingStatus::Waived,
            'refund_amount' => 0,
            'closed_at' => now()->toDateString(),
        ], allowZero: true));
    }

    /** @throws ValidationException */
    private function assertEnabled(Unit $unit): void
    {
        if (! static::enabledFor($unit->property_id)) {
            throw ValidationException::withMessages(['amount' => __('Holding deposit is turned off for this property.')]);
        }
    }

    /** @throws ValidationException */
    private function assertTenantCanBook(Rental $rental): Unit
    {
        $unit = Unit::query()->findOrFail($rental->unit_id);
        $this->assertEnabled($unit);

        if ($rental->status !== RentalStatus::Active) {
            throw ValidationException::withMessages(['amount' => __('This tenant has moved out.')]);
        }
        if ($this->forRental($rental)) {
            throw ValidationException::withMessages(['amount' => __('This tenant already has a holding deposit.')]);
        }

        return $unit;
    }

    /**
     * The money columns of a new booking, in the room's currency at the property's saved rate.
     *
     * @throws ValidationException
     */
    private function row(Unit $unit, float|int|string $amount, array $attributes, bool $allowZero = false): array
    {
        $amount = (float) $amount;
        if (! $allowZero && $amount <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount above zero.')]);
        }

        $currency = Money::normalize($unit->rent_currency);
        $rate = (float) (PropertySetting::where('property_id', $unit->property_id)->value('usd_khr_exchange_rate') ?: 4000);
        $amount = round($amount, Money::decimals($currency));

        return $attributes + [
            'landlord_id' => $unit->landlord_id,
            'unit_id' => $unit->getKey(),
            'amount' => $amount,
            'currency' => $currency,
            'amount_usd' => Money::convert($amount, $currency, 'USD', $rate),
            'amount_khr' => Money::convert($amount, $currency, 'KHR', $rate),
            'exchange_rate' => $rate,
            'created_by_id' => auth()->id(),
        ];
    }

    /** @throws ValidationException */
    public function addDeduction(Booking $booking, string $reason, float|string $amount): BookingDeduction
    {
        $this->assertOpen($booking);

        $amount = round((float) $amount, Money::decimals($booking->currency));
        $left = $booking->refundDue();

        if ($amount <= 0) {
            throw ValidationException::withMessages(['deductionAmount' => __('Enter an amount above zero.')]);
        }
        if ($amount > $left + 0.0001) {
            throw ValidationException::withMessages(['deductionAmount' => __('You can keep at most :amount.', ['amount' => $booking->format($left)])]);
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['deductionReason' => __('Write why you keep this money.')]);
        }

        return $booking->deductions()->create([
            'landlord_id' => $booking->landlord_id,
            'reason' => trim($reason),
            'amount' => $amount,
            'created_by_id' => auth()->id(),
        ]);
    }

    public function removeDeduction(Booking $booking, int $deductionId): void
    {
        $this->assertOpen($booking);
        $booking->deductions()->whereKey($deductionId)->delete();
    }

    /**
     * Give the rest back and close the booking. A booking that is still Held is
     * cancelled; one that became a deposit is settled — but only after the tenancy ended.
     *
     * @throws ValidationException
     */
    public function settle(Booking $booking): Booking
    {
        $this->assertOpen($booking);

        if ($booking->status === BookingStatus::MovedIn && $booking->rental?->status === RentalStatus::Active) {
            throw ValidationException::withMessages(['settle' => __('The tenant still lives here. Settle after they move out.')]);
        }

        $booking->update([
            'status' => $booking->status === BookingStatus::Held ? BookingStatus::Cancelled : BookingStatus::Settled,
            'refund_amount' => $booking->refundDue(),
            'closed_at' => now()->toDateString(),
        ]);

        return $booking;
    }

    /** A booking holds money only while it is open. */
    private function assertOpen(Booking $booking): void
    {
        if (! $booking->status->isOpen()) {
            throw ValidationException::withMessages(['settle' => __('This holding deposit is already closed.')]);
        }
    }

    // ---------------------------------------------------------------------
    // Move-in hooks (called from Rental / InvoiceBuilderService)
    // ---------------------------------------------------------------------

    /**
     * The deposit a new tenancy must carry so the booking money is part of it:
     * the booking becomes the tenant's deposit, never a second one on top.
     */
    public function depositFloorFor(int $unitId, string $currency): float
    {
        $booking = $this->openFor($unitId);

        return $booking && $booking->status === BookingStatus::Held && $booking->currency === $currency
            ? (float) $booking->amount
            : 0.0;
    }

    /** The tenant is in: the held booking becomes their deposit. */
    public function markMovedIn(Rental $rental): void
    {
        $booking = $this->openFor((int) $rental->unit_id);

        if ($booking && $booking->status === BookingStatus::Held) {
            $booking->update(['status' => BookingStatus::MovedIn, 'rental_id' => $rental->getKey()]);
        }
    }

    /**
     * The first invoice carries the deposit line (the booking amount); the booking money
     * was paid earlier, so record it as a payment on that invoice. Version 1: rent 200 +
     * deposit 50 = 250, booking 50 already paid → 200 left to pay.
     */
    public function applyToFirstInvoice(Rental $rental, Invoice $invoice): void
    {
        $booking = $this->openFor((int) $rental->unit_id);

        // The room's open booking may still be the previous tenant's (MovedIn, waiting to be
        // settled after move-out): their money must never be paid onto the next tenant's bill.
        $someoneElses = $booking && $booking->rental_id !== null && (int) $booking->rental_id !== (int) $rental->getKey();

        if (! $booking || $someoneElses || $booking->applied_invoice_id || (float) $rental->security_deposit < (float) $booking->amount) {
            return;
        }

        DB::transaction(function () use ($booking, $rental, $invoice): void {
            $booking->update([
                'status' => BookingStatus::MovedIn,
                'rental_id' => $rental->getKey(),
                'applied_invoice_id' => $invoice->getKey(),
            ]);

            $invoice->lines()
                ->where('billing_classification', 'security_deposit')
                ->update(['description' => 'Holding deposit']);

            $invoice->recordPayment([
                'amount' => $booking->amount,
                'currency' => $booking->currency,
                'paid_at' => $booking->paid_at,
                'note' => 'Booking paid on '.$booking->paid_at->format('d-m-Y'),
            ]);
        });
    }
}
