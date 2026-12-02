<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Rental;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a mistaken invoice so the room can be billed again, as if it had never
 * been made.
 *
 * - Refused once money is recorded on it: payments would be left on a hidden
 *   invoice and drop out of every total. Booking money applied to a move-in
 *   invoice is a payment, so that invoice is covered too.
 * - Its lines are removed for real. The invoice itself is only soft-deleted, but
 *   a line holds its meter reading (invoice_lines.utility_usage_id is unique:
 *   "each reading billed exactly once"). If the line stayed, the reading would
 *   stay "already billed" and the next invoice could not bill it.
 * - If this invoice moved the tenancy's next billing date forward, that date is
 *   moved back so the same period is offered again.
 */
class DeleteInvoiceService
{
    public static function hasMoney(Invoice $invoice): bool
    {
        return $invoice->payments()->exists() || (float) $invoice->amount_paid > 0.004;
    }

    /** @throws ValidationException */
    public function delete(Invoice $invoice): void
    {
        if (static::hasMoney($invoice)) {
            throw ValidationException::withMessages(['invoice' => __('This invoice has payments, so it cannot be deleted.')]);
        }

        DB::transaction(function () use ($invoice): void {
            // A query delete: no per-line recalculation of an invoice that is about to go.
            $invoice->lines()->delete();

            $rental = $invoice->rental_id ? Rental::withoutGlobalScopes()->find($invoice->rental_id) : null;
            if ($rental && $invoice->period_start && $invoice->period_end && $rental->next_invoice_date) {
                $advancedTo = [
                    $invoice->period_end->copy()->addDay()->toDateString(),
                    $invoice->period_end->copy()->addDay()->startOfMonth()->toDateString(),
                ];
                if (in_array($rental->next_invoice_date->toDateString(), $advancedTo, true)) {
                    $rental->withoutEvents(fn () => $rental->update(['next_invoice_date' => $invoice->period_start->toDateString()]));
                }
            }

            $invoice->delete();
        });
    }
}
