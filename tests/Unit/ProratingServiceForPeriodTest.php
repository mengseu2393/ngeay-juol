<?php

namespace Tests\Unit;

use App\Services\ProratingService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * /m2's rent rule (decided with the owner 2026-11-30): any period is priced by
 * its days — whole months at the full rent, every day left over at the rent ÷
 * the days of that day's own month. The owner's example: moved in 15 Nov
 * (move-in bill 15 Nov → 14 Dec), everyone is billed on the 1st, so the 1 Jan
 * bill is 15 Dec → 1 Jan = $17.42 of a $30 rent, and from then on $30.
 */
class ProratingServiceForPeriodTest extends TestCase
{
    private function rent(string $start, string $end, float $rent = 30, string $currency = 'USD'): float
    {
        return ProratingService::forPeriod($rent, Carbon::parse($start), Carbon::parse($end), $currency);
    }

    public function test_the_owners_example_month_by_month(): void
    {
        $this->assertSame(30.0, $this->rent('2026-11-15', '2026-12-14')); // the move-in bill
        $this->assertSame(17.42, $this->rent('2026-12-15', '2027-01-01')); // 18 days × 30/31
        $this->assertSame(30.0, $this->rent('2027-01-02', '2027-02-01'));
        $this->assertSame(30.0, $this->rent('2027-02-02', '2027-03-01'));
    }

    public function test_a_part_month_is_paid_by_the_day_of_its_own_month(): void
    {
        $this->assertSame(16.0, $this->rent('2026-11-15', '2026-11-30')); // 16 days × 30/30
        // 25–28 Feb at 30/28 + 1–3 Mar at 30/31
        $this->assertSame(round(4 * 30 / 28 + 3 * 30 / 31, 2), $this->rent('2027-02-25', '2027-03-03'));
    }

    /** The old wizard charged one rent for any period of a month or more — a forgotten month was lost. */
    public function test_a_missed_month_is_never_lost(): void
    {
        $this->assertSame(60.0, $this->rent('2027-01-02', '2027-03-01'));
        $this->assertSame(round(60 + 2 * 30 / 31, 2), $this->rent('2027-01-02', '2027-03-03'));
    }

    public function test_a_month_that_starts_on_a_day_the_next_month_lacks_ends_on_its_last_day(): void
    {
        $this->assertSame(30.0, $this->rent('2027-01-31', '2027-02-28'));
        $this->assertSame(30.0, $this->rent('2027-03-31', '2027-04-30'));
    }

    public function test_an_empty_period_is_free_and_riel_has_no_decimals(): void
    {
        $this->assertSame(0.0, $this->rent('2027-01-02', '2027-01-01'));
        $this->assertSame(round(18 * 120000 / 31), $this->rent('2026-12-15', '2027-01-01', 120000, 'KHR'));
    }
}
