<?php
/**
 * Financial-year periods and balance carry-forward.
 *
 * Nothing is copied between years: a period's opening balance is simply every bill and payment
 * dated before the period start, so outstanding amounts carry into the next FY by themselves.
 */

/**
 * Date range of a financial year ('26-27' = 1 Apr 2026 to 31 Mar 2027). Defaults to the FY chosen
 * in the header switcher. Returns ['fy' => '26-27', 'from' => 'Y-m-d', 'to' => 'Y-m-d', 'label' => 'FY 2026-27'].
 */
function fyRange($fy = null) {
    $fy = $fy ?: getFinancialYear();
    if (!preg_match('/^(\d{2})-(\d{2})$/', (string)$fy, $m) || (int)$m[2] !== ((int)$m[1] + 1) % 100) {
        $fy = getFinancialYear(null, true); // malformed value in the session: fall back to today's FY
        preg_match('/^(\d{2})-(\d{2})$/', $fy, $m);
    }
    $start = 2000 + (int)$m[1];
    return [
        'fy' => $fy,
        'from' => sprintf('%04d-04-01', $start),
        'to' => sprintf('%04d-03-31', $start + 1),
        'label' => sprintf('FY %04d-%02d', $start, ($start + 1) % 100),
    ];
}

/**
 * Statement period from the request: ?from_date=&to_date= (custom), ?period=all (all time),
 * otherwise the selected FY. Returns ['from' => ?string, 'to' => ?string, 'mode' => 'fy'|'custom'|'all', 'label' => string].
 */
function statementPeriodFromRequest(array $src = null) {
    $src = $src ?? $_GET;
    $valid = fn($d) => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
    if (($src['period'] ?? '') === 'all') {
        return ['from' => null, 'to' => null, 'mode' => 'all', 'label' => 'All time'];
    }
    $from = $valid($src['from_date'] ?? null);
    $to = $valid($src['to_date'] ?? null);
    if ($from || $to) {
        if ($from && $to && $from > $to) [$from, $to] = [$to, $from];
        $label = ($from ? date('d M Y', strtotime($from)) : 'Start') . ' to ' . ($to ? date('d M Y', strtotime($to)) : 'Today');
        return ['from' => $from, 'to' => $to, 'mode' => 'custom', 'label' => $label];
    }
    $fy = fyRange();
    return ['from' => $fy['from'], 'to' => $fy['to'], 'mode' => 'fy', 'label' => $fy['label']];
}

/**
 * Split ledger entries for a period: entries before $from become the opening balance (brought forward),
 * entries after $to are left out, the rest are returned in their original order.
 *
 * @param callable $dateOf  fn(array $entry): string  date of the entry (Y-m-d or datetime)
 * @param callable $effect  fn(array $entry): float   signed effect on the balance (+ bill, - payment, 0 none)
 * @return array ['opening' => float, 'entries' => array]
 */
function splitLedgerByPeriod(array $entries, $from, $to, callable $dateOf, callable $effect) {
    $opening = 0.0;
    $kept = [];
    foreach ($entries as $e) {
        $d = substr((string)$dateOf($e), 0, 10);
        if ($from && $d !== '' && $d < $from) {
            $opening += (float)$effect($e);
            continue;
        }
        if ($to && $d !== '' && $d > $to) continue;
        $kept[] = $e;
    }
    return ['opening' => round($opening, 2), 'entries' => $kept];
}
