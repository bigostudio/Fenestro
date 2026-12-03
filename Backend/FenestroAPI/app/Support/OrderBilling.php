<?php

namespace App\Support;

/**
 * Customer & Order Record: billing values for an order whose GST rate is NOT 18% (approved 2026-12-02).
 *
 *   Order_Value                  = Order_Area_SFT × Rate_Per_SFT
 *   R_GST                        = Order_Value × GST_Rate            (GST_Rate as a fraction: 10% = 0.10)
 *   Billable_Base_Value          = R_GST / 0.18                      (always the fixed constant 0.18)
 *   Billable_Total_Invoice_Value = R_GST + Billable_Base_Value
 *
 * Example: 580 SFT × ₹1,400 at 10% → Order Value 812000, R-GST 81200, Billable Base 451111.1111,
 * Billable Total 532311.1111.
 *
 * Exact decimal arithmetic (bcmath) with no intermediate rounding; each value is rounded half-up to
 * 4 decimals only when it is returned. The frontend (OrderManagement/dashboard.html, gstBilling) uses
 * the same formulas with exact integer arithmetic, so both give identical figures.
 *
 * At exactly 18% the order keeps its existing calculation and nothing extra is returned (null).
 * These values are shown alongside the order; they never change its stored amounts, invoice
 * amount, receipts or outstanding balance.
 */
final class OrderBilling
{
    /** Decimal places in the returned values (display rounding only). */
    public const DECIMALS = 4;

    /** Working precision for the exact intermediate values. */
    private const SCALE = 40;

    /**
     * @return array{orderValue:string,gstRate:string,rGst:string,billableBase:string,billableTotal:string}|null
     */
    public static function forOrder(float|int|string|null $sft, float|int|string|null $rate, float|int|string|null $taxPercent): ?array
    {
        $tax = self::decimal($taxPercent);
        if (bccomp($tax, '18', self::SCALE) === 0) {
            return null; // 18%: existing behaviour, no extra values
        }
        $orderValue = bcmul(self::decimal($sft), self::decimal($rate), self::SCALE);
        $gstRate = bcdiv($tax, '100', self::SCALE);                       // 10 → 0.10
        $rGst = bcmul($orderValue, $gstRate, self::SCALE);                 // Formula 1
        $base = bcdiv($rGst, '0.18', self::SCALE);                         // Formula 2 (fixed 0.18)
        $total = bcadd($rGst, $base, self::SCALE);                         // Formula 3

        return [
            'orderValue'    => self::round($orderValue),
            'gstRate'       => self::round($tax),
            'rGst'          => self::round($rGst),
            'billableBase'  => self::round($base),
            'billableTotal' => self::round($total),
        ];
    }

    /** A number as an exact decimal string (floats via their shortest round-trip form, e.g. 0.1 → "0.1"). */
    private static function decimal(float|int|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return '0';
            }
            $value = var_export($value, true); // shortest repr that round-trips, e.g. 1400.0, 0.1, 1.0E-5
        }
        $value = trim((string) $value);
        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/', $value, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return '0';
        }
        $digits = $m[2].($m[3] ?? '');
        $point = strlen($m[2]) + (int) ($m[4] ?? 0);
        if ($point <= 0) {
            $digits = str_repeat('0', 1 - $point).$digits;
            $point = 1;
        } elseif ($point > strlen($digits)) {
            $digits .= str_repeat('0', $point - strlen($digits));
        }
        $out = substr($digits, 0, $point).(strlen($digits) > $point ? '.'.substr($digits, $point) : '');

        return ($m[1] === '-' ? '-' : '').$out;
    }

    /** Round half away from zero to DECIMALS places; trailing zeros kept (e.g. "81200.0000"). */
    private static function round(string $value): string
    {
        $half = '0.'.str_repeat('0', self::DECIMALS).'5';
        $neg = str_starts_with($value, '-');

        return ($neg ? '-' : '').bcadd(ltrim($value, '-'), $half, self::DECIMALS);
    }
}
