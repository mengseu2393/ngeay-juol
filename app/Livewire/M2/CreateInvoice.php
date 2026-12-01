<?php

namespace App\Livewire\M2;

use App\Livewire\Concerns\BuildsMonthlyBilling;
use App\Models\Invoice;
use App\Models\PropertySetting;
use App\Models\Rental;
use App\Models\Unit;
use App\Support\ActiveProperty;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /m2/rooms/{unit}/invoice — the Room screen's "Create invoice" button: bill
 * this one room. It is the app's monthly-billing wizard
 * (Concerns\BuildsMonthlyBilling — period from the last invoice to the date
 * picked here, readings, charge rules, duplicate / low-reading checks, one
 * transaction per invoice through InvoiceBuilderService) run in its hand-picked
 * ("manual") mode for just this room's tenancy, on one page: readings, a live
 * total, a confirmation, the result.
 *
 * $rooms is a public, client-writable Livewire property; the trait re-checks
 * ownership before it writes anything. Messages are shown inline ($notice) —
 * there is no Filament here.
 */
#[Layout('m2.layout')]
class CreateInvoice extends Component
{
    use BuildsMonthlyBilling {
        mount as protected traitMount;
        openCreateConfirmation as protected traitOpenCreateConfirmation;
        createInvoices as protected traitCreateInvoices;
    }

    /** At most this many "Other charges" rows on one invoice. */
    public const EXTRA_LIMIT = 10;

    /**
     * "Other charges": optional one-off lines for THIS invoice only — a repair to add,
     * a discount to take off. Never repeated next month (monthly services are utilities).
     * Each is in the rent's currency.
     *
     * @var array<int, array{label: string, amount: string, sign: string}> sign: add | off
     */
    public array $extras = [];

    public Unit $unit;

    public ?string $notice = null;

    public string $noticeLevel = 'warning';

    public function mount(Unit $unit): void
    {
        abort_unless(Auth::user()?->can('create', Invoice::class), 403);

        $this->unit = $unit;
        ActiveProperty::set($unit->property_id);

        $rental = $unit->activeRental;

        if (! $rental) {
            $this->step = 'vacant';

            return;
        }

        $this->traitMount();

        if ($this->step === 'blocked') {
            return;
        }

        $this->manualMode = true;
        $this->selectedRentalIds = [$rental->id];
        $this->startBilling();
    }

    protected function notify(string $title, ?string $body = null, string $level = 'warning'): void
    {
        // The long "Billing complete" breakdown is for toasts; the result card says what happened.
        $this->notice = $title;
        $this->noticeLevel = $level;
    }

    /**
     * /m2's rent rule: the period is priced by its days, whatever bill it is —
     * whole months at full rent, the rest per day (ProratingService::forPeriod).
     * Moved in 15 Nov (move-in bill 15 Nov → 14 Dec), billed on 1 Jan: 15 Dec → 1 Jan
     * = 18 days = $17.42 of a $30 rent; billed on 1 Feb: 2 Jan → 1 Feb = $30.
     */
    protected function pricesRentByDays(): bool
    {
        return true;
    }

    /**
     * /m2 has no "Monthly billing" switch (owner, 2026-12-01): a room can always be
     * billed here, whatever the property's monthly_billing_enabled says (/m and
     * /app still honour it). The property only has to exist.
     */
    protected function isBillingEnabled(?int $propertyId): bool
    {
        return $propertyId !== null;
    }

    /** A single room is billed to the date picked here (default today), not the property's next due date. */
    protected function suggestIssueDate(?int $propertyId): string
    {
        return now()->toDateString();
    }

    /** A new billing date moves the period end, so the room (and its readings) is built again. */
    public function updatedIssueDate(): void
    {
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->issueDate) === 1
            ? Carbon::createFromFormat('!Y-m-d', $this->issueDate)
            : null;

        if (! $date || $date->format('Y-m-d') !== $this->issueDate) {
            $this->issueDate = now()->toDateString();
        }

        if ($this->step === 'reading') {
            $this->showCreateConfirmation = false;
            $this->notice = null;
            $this->loadRooms();
        }
    }

    /** The quick picks above "Other": tapping one adds a row with that name (a discount takes off). */
    public static function extraPresets(): array
    {
        return [
            'discount' => __('Discount'),
            'repair' => __('Repair'),
            'cleaning' => __('Cleaning'),
            'key' => __('Key'),
        ];
    }

    public function addExtra(string $preset = ''): void
    {
        if (count($this->extras) >= self::EXTRA_LIMIT) {
            return;
        }

        $this->extras[] = [
            'label' => static::extraPresets()[$preset] ?? '',
            'amount' => '',
            'sign' => $preset === 'discount' ? 'off' : 'add',
        ];
        $this->showCreateConfirmation = false;
    }

    public function removeExtra(int $index): void
    {
        unset($this->extras[$index]);
        $this->extras = array_values($this->extras);
        $this->showCreateConfirmation = false;
        $this->resetValidation();
    }

    /** A changed charge changes the total: ask again before creating. */
    public function updatedExtras(): void
    {
        $this->showCreateConfirmation = false;
    }

    public function openCreateConfirmation(): void
    {
        $this->validateExtras();
        $this->traitOpenCreateConfirmation();
    }

    public function createInvoices(): void
    {
        $this->validateExtras();
        $this->traitCreateInvoices();

        if (($this->resultSummary['created'] ?? 0) > 0) {
            $this->extras = [];
        }
    }

    /**
     * Each row needs a name and an amount above 0, and taking off can never bring the
     * bill below zero.
     *
     * @throws ValidationException
     */
    protected function validateExtras(): void
    {
        if ($this->extras === []) {
            return;
        }

        $this->validate([
            'extras' => ['array', 'max:'.self::EXTRA_LIMIT],
            'extras.*.label' => ['required', 'string', 'max:100'],
            'extras.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'extras.*.sign' => ['required', 'in:add,off'],
        ], [], [
            'extras.*.label' => __('Name'),
            'extras.*.amount' => __('Amount'),
        ]);

        if ($this->rooms !== [] && $this->billTotals()['total'] < -0.004) {
            $this->showCreateConfirmation = false;

            throw ValidationException::withMessages(['extras' => __('You cannot take off more than the bill.')]);
        }
    }

    /** The rows as signed numbers in the rent's currency; a row still being typed counts as 0. */
    protected function extraAmounts(): array
    {
        return array_map(function (array $extra): float {
            $amount = is_numeric($extra['amount'] ?? null) ? max(0.0, (float) $extra['amount']) : 0.0;

            return ($extra['sign'] ?? 'add') === 'off' ? -$amount : $amount;
        }, $this->extras);
    }

    /**
     * The bill as the screen shows it: rent + every utility + the other charges, kept per
     * currency (USD and riel are not added together) and as one USD figure for the check.
     *
     * @return array{display: string, total: float}
     */
    protected function billTotals(): array
    {
        $room = $this->rooms[0] ?? null;
        $usd = 0.0;
        $khr = 0.0;
        $add = function (float $amount, ?string $currency) use (&$usd, &$khr): void {
            if (Money::normalize($currency) === 'KHR') {
                $khr += $amount;
            } else {
                $usd += $amount;
            }
        };

        if ($room) {
            $add((float) ($room['rent'] ?? 0), $room['rent_currency'] ?? 'USD');
            foreach ($room['utilities'] as $index => $utility) {
                $add((float) $this->utilityPreview(0, $index)['charge'], $utility['currency'] ?? 'USD');
            }
            foreach ($this->extraAmounts() as $amount) {
                $add($amount, $room['rent_currency'] ?? 'USD');
            }
        }

        $rate = (float) (PropertySetting::where('property_id', $this->propertyId)->value('usd_khr_exchange_rate') ?: 4000);

        return [
            'display' => $this->formatTotal($usd, $khr),
            'total' => round($usd + $khr / $rate, 2),
        ];
    }

    /** Like formatMixedTotal(), but a total taken below zero still shows (as a minus). */
    private function formatTotal(float $usd, float $khr): string
    {
        if (round($usd, 2) != 0.0 && round($khr) != 0.0) {
            return Money::format($usd, 'USD').' + '.Money::format($khr, 'KHR');
        }

        return round($khr) != 0.0 ? Money::format($khr, 'KHR') : Money::format($usd, 'USD');
    }

    /** "Other charges" go on the invoice as one-off lines; a discount is a negative line. */
    protected function extraInvoiceLines(Rental $rental): array
    {
        $currency = Money::normalize($rental->monthly_rent_currency ?: 'USD');
        $lines = [];

        foreach ($this->extras as $index => $extra) {
            $amount = $this->extraAmounts()[$index];
            if ($amount == 0.0 || trim((string) ($extra['label'] ?? '')) === '') {
                continue;
            }

            $lines[] = [
                'description' => trim((string) $extra['label']),
                'amount' => round($amount, Money::decimals($currency)),
                'currency' => $currency,
                'billing_classification' => $amount < 0 ? 'discount' : 'fee',
            ];
        }

        return $lines;
    }

    public function utilityIsNotBilled(array $utility): bool
    {
        return in_array((string) ($utility['state_override'] ?? 'normal'), ['not_applicable', 'skipped_this_cycle'], true);
    }

    public function render()
    {
        $summary = $this->rooms !== [] ? $this->roomSummary(0) : null;
        if ($summary) {
            $summary['estimated_total_display'] = $this->billTotals()['display'];
        }

        return view('livewire.m2.create-invoice', [
            'room' => $this->rooms[0] ?? null,
            'summary' => $summary,
            'extraPresets' => static::extraPresets(),
            'blocked' => $this->rooms === [] || $this->firstBlockingRoomIndex() !== null,
            'createdId' => $this->resultSummary['invoice_ids'][0] ?? null,
        ])->title(__('Create invoice'));
    }
}
