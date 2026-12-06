<?php

namespace App\Livewire\M2;

use App\Enums\FirstMonthBillingMode;
use App\Enums\UnitStatus;
use App\Livewire\Mobile\PropertySettings as MobilePropertySettings;
use App\Models\Property;
use App\Models\Unit;
use App\Services\PropertySettingsService;
use App\Support\ActiveProperty;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;

/**
 * /m2/settings/property and /m2/settings/property/{section} — the active
 * property's settings. The hub lists five sections; each opens its own screen
 * with its own Save. All the logic (validation, services, permissions, the
 * subscription write lock) is /m's PropertySettings; only the screens, the
 * addresses and the "Rent & move-in" save are /m2's. A saved section goes back
 * to the hub with a toast.
 */
#[Layout('m2.layout')]
class PropertySettings extends MobilePropertySettings
{
    public const SECTIONS = ['details', 'billing', 'move-in', 'contacts', 'opening'];

    /** null = the hub */
    #[Locked]
    public ?string $section = null;

    public function mount(?string $section = null): void
    {
        parent::mount();

        $this->section = in_array($section, self::SECTIONS, true) ? $section : null;

        // Opening readings only exist for metered utilities; without one there is nothing to show.
        if ($this->section === 'opening' && $this->propertyId && $this->meteredUtilities()->isEmpty()) {
            $this->redirectRoute('m2.property', navigate: true);
        }
    }

    /**
     * "Rent & move-in" is the one screen for how a property bills: three on/off
     * switches — the invoice reminder, booking money and the invoice at move-in.
     * /m2 has no "Monthly billing" switch (owner, 2026-12-01): rooms are always
     * billable here. In its place, "Invoice reminder" decides whether Home lists
     * this property's rooms that still need this month's invoice.
     */
    protected function fillAll(): void
    {
        parent::fillAll();

        $setting = $this->setting();

        $this->moveIn['booking_enabled'] = (bool) $setting->booking_enabled;
        $this->moveIn['invoice_reminder_enabled'] = (bool) ($setting->invoice_reminder_enabled ?? true);
    }

    /**
     * Saves the three switches. /m2 has one rent rule, so nothing else is asked:
     * the move-in invoice is always a whole month from the move-in day (the full-month
     * mode — no prorated or half-month first month), and every later bill is priced
     * by its days on the Create invoice screen. There is no "collect payment first"
     * in /m2 (owner, 2026-11-30), so saving turns it off. Requirement presets and
     * deposit months are not used by /m2 (the deposit is typed on Add tenant), so they
     * are left as they are.
     */
    public function saveMoveIn(): void
    {
        if (! $this->writableProperty()) {
            return;
        }

        $data = $this->validate([
            'moveIn.invoice_reminder_enabled' => ['boolean'],
            'moveIn.booking_enabled' => ['boolean'],
            'moveIn.create_invoice_on_move_in' => ['boolean'],
        ], [], [
            'moveIn.invoice_reminder_enabled' => __('Invoice reminder'),
            'moveIn.booking_enabled' => __('Holding deposit'),
            'moveIn.create_invoice_on_move_in' => __('Invoice on move-in'),
        ])['moveIn'];

        app(PropertySettingsService::class)->save($this->setting(), [
            'invoice_reminder_enabled' => (bool) $data['invoice_reminder_enabled'],
            'booking_enabled' => (bool) $data['booking_enabled'],
            'create_invoice_on_move_in' => (bool) $data['create_invoice_on_move_in'],
            'require_first_month_upfront' => false,
            'first_month_billing_mode' => FirstMonthBillingMode::FullMonth->value,
        ]);

        $this->saved('prop-move-in', __('Rent & move-in saved'));
    }

    /** "Other properties" on the hub: open another of this landlord's properties here (LandlordScope limits the ids). */
    public function switchTo(int $propertyId): void
    {
        $property = Property::query()->find($propertyId);
        abort_unless($property, 404);
        Gate::authorize('view', $property);

        ActiveProperty::set($property->id);

        $this->redirectRoute('m2.property', navigate: true);
    }

    /** A section saved: back to the hub, where the toast says so. */
    protected function saved(string $sheet, string $message): void
    {
        $this->fillAll();
        session()->flash('m2-toast', $message);
        $this->redirectRoute('m2.property', navigate: true);
    }

    public function render()
    {
        $data = parent::render()->getData();
        $property = $data['property'];

        $titles = [
            'details' => __('Property details'),
            'billing' => __('Billing'),
            'move-in' => __('Rent & move-in'),
            'contacts' => __('Contacts & property info'),
            'opening' => __('Opening readings'),
        ];

        $others = $property
            ? Property::query()
                ->whereKeyNot($property->id)
                ->withCount([
                    'units',
                    'units as occupied_count' => fn ($q) => $q->where('status', UnitStatus::Occupied->value),
                ])
                ->orderBy('name')
                ->get()
            : collect();

        return view('livewire.m2.property-settings', $data + [
            'title' => $this->section ? $titles[$this->section] : __('Property Settings'),
            'others' => $others,
            'roomCount' => $property ? $property->units()->count() : 0,
            'canAddRoom' => (bool) auth()->user()?->can('create', Unit::class) && (bool) $property?->canTakeAnotherUnit(),
        ])->title($this->section ? $titles[$this->section] : __('Property Settings'));
    }
}
