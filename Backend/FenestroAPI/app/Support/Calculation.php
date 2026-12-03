<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Invoice & Quotation → Calculation (Super Admin only, 2026-11-26): project / month profit distribution to partners.
 *
 * Integer arithmetic only: money in paise, SFT in hundredths, percentages scaled by 10,000 (46.5% = 465,000), each
 * result rounded half-up to the paise. Input limits keep every product inside 64-bit integers.
 *
 * Rules agreed with the owner (2026-11-26):
 *   Total sold      = SFT × rate per SFT (excl. GST), unless typed in manually.
 *   Profit %        = Amount received ÷ Total sold × 100, unless overridden manually.
 *   Profit amount   = Amount not yet recovered (entered by the Super Admin) × Profit %.
 *   Partner share   = Profit amount × partner %;  Deduction = share × deduction %;  Final = share − deduction.
 *   Remaining %     = 100% − the profit % of the project's earlier months (a warning, not a block, when exceeded).
 *   Finalizing needs every input and partner percentages totalling exactly 100%.
 */
class Calculation
{
    public const PCT_SCALE = 10000;          // 1% = 10,000

    public const PCT_100 = 1000000;          // 100%

    public const MAX_PAISE = 100000000000;   // ₹100 crore

    public const MAX_SFT_CENTI = 100000000;  // 10,00,000 SFT

    public const MAX_RATE_PAISE = 10000000;  // ₹1,00,000 per SFT

    public const DEFAULT_DEDUCTION = 300000; // 30% (first month of a project; later months copy the previous month)

    public const MONEY_RE = '/^\d{1,11}(\.\d{1,2})?$/';

    public const PCT_RE = '/^\d{1,3}(\.\d{1,4})?$/';

    public const MONTH_RE = '/^\d{4}-(0[1-9]|1[0-2])$/';

    /** a × b ÷ d rounded half-up (all non-negative). */
    public static function mulDiv(int $a, int $b, int $d): int
    {
        return intdiv(2 * $a * $b + $d, 2 * $d);
    }

    /** "1234.5" → 123450 (×10^places), string arithmetic only; null for blank. */
    public static function scaled(?string $value, int $places, string $re, string $field): ?int
    {
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        $v = str_replace(',', '', $v);
        if (! preg_match($re, $v)) {
            throw ValidationException::withMessages([$field => 'Enter a valid non-negative number.']);
        }
        [$int, $frac] = array_pad(explode('.', $v, 2), 2, '');

        return (int) $int * (10 ** $places) + (int) str_pad($frac, $places, '0');
    }

    public static function money(?string $v, string $field): ?int
    {
        $p = self::scaled($v, 2, self::MONEY_RE, $field);
        if ($p !== null && $p > self::MAX_PAISE) {
            throw ValidationException::withMessages([$field => 'Amount is too large (maximum ₹100 crore).']);
        }

        return $p;
    }

    public static function pct(?string $v, string $field): ?int
    {
        $p = self::scaled($v, 4, self::PCT_RE, $field);
        if ($p !== null && $p > self::PCT_100) {
            throw ValidationException::withMessages([$field => 'A percentage cannot be more than 100%.']);
        }

        return $p;
    }

    /** 123450 → "1234.50" (paise), 465000 → "46.5" (pct), 500000 → "5000" (SFT). */
    public static function unscale(?int $v, int $places, bool $trim = false): ?string
    {
        if ($v === null) {
            return null;
        }
        $d = 10 ** $places;
        $s = intdiv($v, $d).'.'.str_pad((string) ($v % $d), $places, '0', STR_PAD_LEFT);

        return $trim ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    public static function moneyStr(?int $p): ?string
    {
        return self::unscale($p, 2);
    }

    /** "2026-11" → "November 2026" */
    public static function monthName(string $ym): string
    {
        return \Carbon\Carbon::createFromFormat('!Y-m', $ym)->format('F Y');
    }

    /** 9300000 → "₹93,000.00" (Indian digit grouping). */
    public static function inr(?int $p): string
    {
        if ($p === null) {
            return '—';
        }
        $neg = $p < 0;
        $p = abs($p);
        $r = (string) intdiv($p, 100);
        if (strlen($r) > 3) {
            $head = substr($r, 0, -3);
            $r = ltrim(strrev(implode(',', str_split(strrev($head), 2))), ',').','.substr($r, -3);
        }

        return ($neg ? '−' : '').'₹'.$r.'.'.str_pad((string) ($p % 100), 2, '0', STR_PAD_LEFT);
    }

    public const LABELS = [
        'sft_centi' => 'Total SFT', 'rate_paise' => 'Rate per SFT', 'sold_paise' => 'Total sold amount',
        'sold_manual' => 'Total sold entered manually', 'received_paise' => 'Amount received',
        'unrecovered_paise' => 'Amount not yet recovered', 'profit_pct' => 'Profit %', 'profit_manual' => 'Profit % override',
        'deduction_pct' => 'Deduction %', 'partner_override' => 'Partner % for this month', 'notes' => 'Notes',
    ];

    public static function pctStr(?int $p): ?string
    {
        return self::unscale($p, 4, true);
    }

    /**
     * The calculation for one month.
     *
     * @param  array{sft_centi:?int,rate_paise:?int,sold_paise:?int,sold_manual:bool,received_paise:?int,unrecovered_paise:?int,profit_pct:?int,profit_manual:bool,deduction_pct:int}  $in
     * @param  list<array{partner_id:int,name:string,pct:int}>|null  $partners  null when no partner percentages apply
     * @param  int|null  $remainingBefore  Remaining % before this month (×10,000; may be negative)
     */
    public static function compute(array $in, ?array $partners, ?int $remainingBefore = null): array
    {
        $problems = [];   // block finalizing
        $warnings = [];   // shown, never block

        // Total sold
        $soldAuto = null;
        if ($in['sft_centi'] !== null && $in['rate_paise'] !== null) {
            $soldAuto = self::mulDiv($in['sft_centi'], $in['rate_paise'], 100);
        }
        $sold = $in['sold_manual'] ? $in['sold_paise'] : $soldAuto;
        if ($sold === null) {
            $problems[] = ['key' => 'sold', 'message' => $in['sold_manual'] ? 'Enter the total sold amount.' : 'Enter the total SFT sold and the rate per SFT.'];
        } elseif ($sold > self::MAX_PAISE) {
            $problems[] = ['key' => 'sold', 'message' => 'Total sold amount is too large (maximum ₹100 crore).'];
            $sold = null;
        } elseif ($sold === 0) {
            $problems[] = ['key' => 'sold', 'message' => 'Total sold amount is zero.'];
        }

        $received = $in['received_paise'];
        if ($received === null && ! $in['profit_manual']) {
            $problems[] = ['key' => 'received', 'message' => 'Enter the amount received (or enter the profit % manually).'];
        } elseif ($sold && $received !== null && $received > $sold) {
            $warnings[] = ['key' => 'received', 'message' => 'The amount received is more than the total sold amount.'];
        }

        // Profit %
        $profitAuto = ($sold && $received !== null) ? self::mulDiv($received, self::PCT_100, $sold) : null;
        $profitPct = $in['profit_manual'] ? $in['profit_pct'] : $profitAuto;
        if ($profitPct === null) {
            $problems[] = ['key' => 'profit_pct', 'message' => $in['profit_manual'] ? 'Enter the profit percentage.' : 'The profit percentage needs the total sold amount and the amount received.'];
        } elseif ($profitPct > self::PCT_100) {
            $problems[] = ['key' => 'profit_pct', 'message' => 'The profit percentage is more than 100%.'];
        }
        if ($profitPct !== null && $remainingBefore !== null && $profitPct > $remainingBefore) {
            $warnings[] = ['key' => 'remaining', 'message' => 'This month\'s profit % ('.self::pctStr($profitPct).'%) is more than the project\'s remaining % ('.self::pctStr($remainingBefore).'%).'];
        }

        $base = $in['unrecovered_paise'];
        if ($base === null) {
            $problems[] = ['key' => 'unrecovered', 'message' => 'Enter the amount not yet recovered (the profit is calculated on it).'];
        }

        $deduction = $in['deduction_pct'];

        $profit = ($base !== null && $profitPct !== null && $profitPct <= self::PCT_100) ? self::mulDiv($base, $profitPct, self::PCT_100) : null;

        // Partners
        $rows = [];
        $pctTotal = 0;
        if ($partners === null || $partners === []) {
            $problems[] = ['key' => 'partners', 'message' => 'No partner percentages apply to this month. Add partners in Partner Management (effective from this month or earlier).'];
        } else {
            foreach ($partners as $p) {
                $pctTotal += $p['pct'];
            }
            if ($pctTotal !== self::PCT_100) {
                $problems[] = ['key' => 'partners', 'message' => 'Partner percentages total '.self::pctStr($pctTotal).'%; they must total exactly 100% before finalizing.'];
            }
        }
        $tot = ['pct' => $pctTotal, 'gross' => 0, 'deduction' => 0, 'final' => 0];
        foreach ($partners ?? [] as $p) {
            $gross = $profit !== null ? self::mulDiv($profit, $p['pct'], self::PCT_100) : null;
            $ded = $gross !== null ? self::mulDiv($gross, $deduction, self::PCT_100) : null;
            $final = $gross !== null ? $gross - $ded : null;
            $rows[] = ['partner_id' => $p['partner_id'], 'name' => $p['name'], 'pct' => $p['pct'], 'gross' => $gross, 'deduction' => $ded, 'final' => $final];
            if ($gross !== null) {
                $tot['gross'] += $gross;
                $tot['deduction'] += $ded;
                $tot['final'] += $final;
            }
        }
        if ($profit === null) {
            $tot['gross'] = $tot['deduction'] = $tot['final'] = null;
        }

        return [
            'sold' => $sold,
            'sold_auto' => $soldAuto,
            'received' => $received,
            'profit_pct' => $profitPct,
            'profit_pct_auto' => $profitAuto,
            'unrecovered' => $base,
            'profit' => $profit,
            'deduction_pct' => $deduction,
            'partners' => $rows,
            'totals' => $tot,
            // Partner shares are rounded to the paise one by one; any paise left over is shown, never hidden.
            'rounding_difference' => ($profit !== null && $partners && $pctTotal === self::PCT_100) ? $profit - $tot['gross'] : 0,
            'remaining_before' => $remainingBefore,
            'remaining_after' => ($remainingBefore !== null && $profitPct !== null) ? $remainingBefore - $profitPct : null,
            'problems' => $problems,
            'warnings' => $warnings,
        ];
    }
}
