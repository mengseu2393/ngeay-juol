<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\RentalStatus;
use App\Models\Invoice;
use App\Models\PropertySetting;
use App\Models\Rental;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What each room of a property still owes: its unpaid invoices rolled into one
 * row per room, the room that has waited longest first ("priority by due" on
 * the /m2 home sketch). Read-only. Amounts are the invoices' own balance, which
 * is already in the property's currency.
 */
class RoomDueService
{
    /**
     * @return Collection<int, array{unitId: int|null, room: string, tenant: ?string, balance: float, balanceUsd: float, invoices: int, oldest: ?Carbon}> keyed by unit id
     */
    public static function forProperty(int $propertyId): Collection
    {
        return self::build($propertyId);
    }

    /**
     * The same, across every property the signed-in landlord can see (the
     * Invoice landlord scope does the bounding). Room ids are unique across
     * properties, so the result is keyed the same way.
     */
    public static function forAll(): Collection
    {
        return self::build(null);
    }

    /**
     * Eager-load for a room list: each room's active tenancy with `bills_count`,
     * its invoices other than cancelled ones. Owing nothing only means "Paid up"
     * once the tenancy has been billed; before its first invoice it is "No bill yet".
     *
     * @return array<string, \Closure>
     */
    public static function withTenancyBills(): array
    {
        return ['activeRental' => fn ($rental) => $rental->withCount([
            'invoices as bills_count' => fn ($invoice) => $invoice->where('payment_status', '!=', InvoiceStatus::Cancelled->value),
        ])];
    }

    /**
     * Tenancies with no invoice issued yet this calendar month (cancelled ones don't
     * count) — Home's "rooms still need this month's invoice" reminder. A tenant who
     * moved in this month and got the move-in invoice is already billed. Properties
     * whose "Invoice reminder" is off (/m2 Rent & move-in) are left out.
     *
     * @return Collection<int, Rental> each with its unit, ordered by property then room
     */
    public static function unbilledThisMonth(?int $propertyId = null, ?Carbon $today = null): Collection
    {
        $today ??= Carbon::today();
        $from = $today->copy()->startOfMonth()->toDateString();
        $to = $today->copy()->endOfMonth()->toDateString();

        return Rental::query()
            ->where('status', RentalStatus::Active->value)
            ->when($propertyId, fn ($q) => $q->where('property_id', $propertyId))
            ->whereNotIn('property_id', PropertySetting::query()->where('invoice_reminder_enabled', false)->select('property_id'))
            ->whereDate('start_date', '<=', $to)
            ->whereDoesntHave('invoices', fn ($q) => $q
                ->whereBetween('issue_date', [$from, $to])
                ->where('payment_status', '!=', InvoiceStatus::Cancelled->value))
            ->with('unit')
            ->get()
            ->filter(fn (Rental $rental) => $rental->unit !== null)
            ->sort(fn (Rental $a, Rental $b) => ($a->property_id <=> $b->property_id)
                ?: strnatcasecmp((string) $a->unit->room_number, (string) $b->unit->room_number))
            ->values();
    }

    private static function build(?int $propertyId): Collection
    {
        return Invoice::query()
            ->when($propertyId, fn ($q) => $q->where('property_id', $propertyId))
            ->whereIn('payment_status', [InvoiceStatus::Pending->value, InvoiceStatus::Partial->value])
            ->with('rental.unit')
            ->orderBy('issue_date')
            ->get()
            ->filter(fn (Invoice $invoice) => (float) $invoice->balance > 0.009)
            ->groupBy(fn (Invoice $invoice) => $invoice->rental?->unit_id ?? 0)
            ->map(function (Collection $group, $unitId) {
                // Invoices have no due date: "oldest" is when the longest-unpaid one was issued.
                $oldest = $group->min('issue_date');

                return [
                    'unitId' => (int) $unitId ?: null,
                    'room' => $group->first()->rental?->unit?->room_number ?? '—',
                    'tenant' => $group->first()->rental?->occupant_name,
                    'balance' => round((float) $group->sum(fn (Invoice $invoice) => (float) $invoice->balance), 2),
                    // The same debt in US dollars (the invoices' own USD twin), for totals that must be one currency.
                    'balanceUsd' => round((float) $group->sum(fn (Invoice $invoice) => (float) $invoice->balance_usd), 2),
                    'invoices' => $group->count(),
                    'oldest' => $oldest,
                ];
            })
            ->sortBy([['oldest', 'asc'], ['room', 'asc']]);
    }
}
