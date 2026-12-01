<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum InvoiceStatus: int implements HasColor, HasLabel
{
    case Draft = 1;
    case Pending = 2;
    case Partial = 3;
    case Paid = 4;
    case Overdue = 5;
    case Cancelled = 6;

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Pending => __('Unpaid'),         // nothing paid yet
            self::Partial => __('Partly paid'),
            self::Paid => __('Paid'),
            self::Overdue => __('Overdue'),
            self::Cancelled => __('Cancelled'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Pending => 'warning',
            self::Partial => 'info',
            self::Paid => 'success',
            self::Overdue => 'danger',
            self::Cancelled => 'gray',
        };
    }

    /** Statuses that count as settled (no further payment expected). */
    public function isSettled(): bool
    {
        return in_array($this, [self::Paid, self::Cancelled], true);
    }

    /**
     * Statuses a user can pick. Overdue is kept as a case for old rows only: invoices
     * have no due date, so nothing becomes overdue and it is never offered.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->reject(fn (self $case) => $case === self::Overdue)
            ->mapWithKeys(fn (self $case) => [$case->value => $case->getLabel()])
            ->all();
    }
}
