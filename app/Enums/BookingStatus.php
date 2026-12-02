<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Held      — money taken to keep a room; the tenant has not moved in yet.
 * MovedIn   — the tenant moved in; the money is now their deposit, held until move-out.
 * Cancelled — the tenant never moved in; the money was settled (refund minus deductions).
 * Settled   — the tenancy ended; the money was settled.
 * Waived    — the landlord let this tenant in without a holding deposit (amount 0). It still
 *             counts as the tenant's one booking, so it can't be added later.
 */
enum BookingStatus: int implements HasColor, HasLabel
{
    case Held = 1;
    case MovedIn = 2;
    case Cancelled = 3;
    case Settled = 4;
    case Waived = 5;

    public function getLabel(): string
    {
        return match ($this) {
            self::Held => __('Reserved'),
            self::MovedIn => __('Held as deposit'),
            self::Cancelled => __('Cancelled'),
            self::Settled => __('Settled'),
            self::Waived => __('Waived'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Held => 'warning',
            self::MovedIn => 'info',
            self::Cancelled => 'gray',
            self::Settled => 'success',
            self::Waived => 'gray',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Held, self::MovedIn], true);
    }

    /** @return array<int, string> */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case) => [$case->value => $case->getLabel()])
            ->all();
    }
}
