<?php

namespace App\Services;

use App\Enums\FirstMonthBillingMode;
use App\Models\PropertySetting;
use App\Support\Money;
use Carbon\Carbon;

/**
 * Calculates the rent amount due for a (possibly partial) first billing period
 * based on the property's configured FirstMonthBillingMode.
 *
 * All three modes share the same contract:
 *   compute(setting, monthlyRent, periodStart, periodEnd) → float
 *
 * The caller is responsible for distinguishing a "first invoice" from subsequent
 * ones — this service simply applies the rule without making that determination.
 */
class ProratingService
{
    /**
     * Compute the rent charge for the given billing period.
     *
     * @param  PropertySetting|null  $setting  Property-level settings (null → full month).
     * @param  float  $monthlyRent  The tenant's agreed monthly rent.
     * @param  Carbon  $periodStart  First day of the billing period.
     * @param  Carbon  $periodEnd  Last day of the billing period (inclusive).
     * @return float Rounded to 2 decimal places.
     */
    public static function compute(
        ?PropertySetting $setting,
        float $monthlyRent,
        Carbon $periodStart,
        Carbon $periodEnd,
        string $currency = 'USD',
    ): float {
        $mode = $setting?->first_month_billing_mode ?? FirstMonthBillingMode::FullMonth;
        $decimals = Money::decimals($currency);

        $daysInMonth = $periodEnd->daysInMonth ?: 30;

        // Number of days actually covered by this period (inclusive both ends).
        $daysOccupied = $periodStart->diffInDays($periodEnd) + 1;

        // If the period spans a full month (or more) we always charge the full amount
        // regardless of the mode — proration only applies to partial first months.
        if ($daysOccupied >= $daysInMonth) {
            return round($monthlyRent, $decimals);
        }

        return match ($mode) {
            FirstMonthBillingMode::FullMonth => round($monthlyRent, $decimals),

            FirstMonthBillingMode::Prorated => round(
                ($monthlyRent / $daysInMonth) * $daysOccupied,
                $decimals,
            ),

            FirstMonthBillingMode::HalfMonth => self::computeHalfMonth(
                $setting,
                $monthlyRent,
                $periodStart,
                $currency,
            ),
        };
    }

    /**
     * Half-month mode: if the move-in day is AFTER the cutoff day the tenant
     * is charged half a month's rent; otherwise the full month is charged.
     *
     *   move-in day > cutoff_day  →  monthlyRent / 2
     *   move-in day ≤ cutoff_day  →  monthlyRent
     */
    private static function computeHalfMonth(
        ?PropertySetting $setting,
        float $monthlyRent,
        Carbon $periodStart,
        string $currency = 'USD',
    ): float {
        $cutoffDay = $setting?->proration_cutoff_day ?? 15;
        $moveInDay = $periodStart->day;
        $decimals = Money::decimals($currency);

        return $moveInDay > $cutoffDay
            ? round($monthlyRent / 2, $decimals)
            : round($monthlyRent, $decimals);
    }

    /**
     * Rent for any period, by the days (/m2's billing rule): every whole month
     * in it at the full rent, then each day left over at the rent ÷ the days
     * of that day's own calendar month. So 15 Dec → 1 Jan at $30 is 18 days of
     * $30/31 = $17.42; 2 Jan → 1 Feb is one whole month = $30; and a missed
     * month is never lost — 2 Jan → 1 Mar is two whole months = $60.
     *
     * A whole month runs from the start day to the day before the same day next
     * month (15 Nov → 14 Dec). When that day does not exist next month, it ends
     * on that month's last day (31 Jan → 28 Feb).
     */
    public static function forPeriod(float $monthlyRent, Carbon $periodStart, Carbon $periodEnd, string $currency = 'USD'): float
    {
        $start = $periodStart->copy()->startOfDay();
        $end = $periodEnd->copy()->startOfDay();
        $decimals = Money::decimals($currency);

        if ($start->greaterThan($end)) {
            return 0.0;
        }

        $months = 0;
        while (! self::wholeMonthsEnd($start, $months + 1)->greaterThan($end)) {
            $months++;
        }

        $amount = $monthlyRent * $months;
        $day = $months > 0 ? self::wholeMonthsEnd($start, $months)->addDay() : $start->copy();

        for (; $day->lessThanOrEqualTo($end); $day->addDay()) {
            $amount += $monthlyRent / $day->daysInMonth;
        }

        return round($amount, $decimals);
    }

    /** The last day of $months whole months counted from $start. */
    private static function wholeMonthsEnd(Carbon $start, int $months): Carbon
    {
        $target = $start->copy()->startOfMonth()->addMonthsNoOverflow($months);

        return $start->day > $target->daysInMonth
            ? $target->endOfMonth()->startOfDay()
            : $target->setDay($start->day)->subDay();
    }

    /**
     * Calculate the upfront deposit amount for a new tenancy.
     *
     * @return float Deposit amount (may be 0).
     */
    public static function depositAmount(?PropertySetting $setting, float $monthlyRent, string $currency = 'USD'): float
    {
        $months = $setting?->upfront_deposit_months ?? 0;
        $decimals = Money::decimals($currency);

        return round($monthlyRent * max(0, (int) $months), $decimals);
    }
}
