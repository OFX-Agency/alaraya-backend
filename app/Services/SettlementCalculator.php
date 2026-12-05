<?php

namespace App\Services;

use App\Models\Policy;
use App\Models\VehicleDriverAssignment;
use Illuminate\Support\Collection;

/**
 * The one place that knows how a bill is settled with its driver:
 * net = order noloans − bill covenant + driver additions.
 * Positive: the treasury pays the driver. Negative: the rest of the covenant comes back.
 *
 * Everything is in integer cents; amounts read from the database (float casts on
 * DECIMAL(15,2) columns) are rounded to two places once, at the boundary.
 */
class SettlementCalculator
{
    /** Cents of a stored money value (DECIMAL(15,2), possibly cast to float, or null). */
    public static function cents($amount): int
    {
        return ReceiptAccounting::cents(number_format((float) ($amount ?? 0), 2, '.', ''));
    }

    /** JSON number for a cents total, the shape the statement pages already read. */
    public static function toNumber(int $cents): float
    {
        return $cents / 100;
    }

    public static function netCents(int $noloansCents, int $covenantCents, int $extrasCents): int
    {
        return $noloansCents - $covenantCents + $extrasCents;
    }

    /**
     * The bill's car assignments as a collection. A name clash on Policy can make the
     * relation resolve to something else (a bool or a single model); treat that safely.
     */
    public static function assignments(Policy $policy): Collection
    {
        $assignments = $policy->vehicleDriverAssignments;
        if ($assignments instanceof Collection) {
            return $assignments;
        }

        return $assignments instanceof VehicleDriverAssignment ? collect([$assignments]) : collect();
    }

    /** Driver additions on the bill's loaded car assignments (respects any filter used when loading). */
    public static function extrasCents(Policy $policy): int
    {
        $cents = 0;
        foreach (self::assignments($policy) as $assignment) {
            foreach ($assignment->driverExtras ?? [] as $extra) {
                $cents += self::cents($extra->extra_amount);
            }
        }

        return $cents;
    }

    /** Net to settle for one bill, using the order's noloans. */
    public static function policyNetCents(Policy $policy, $noloans): int
    {
        return self::netCents(self::cents($noloans), self::cents($policy->covenant_amount), self::extrasCents($policy));
    }
}
