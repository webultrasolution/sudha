<?php
/**
 * Financial-year periods and balance carry-forward.
 *
 * Nothing is copied between years: a period's opening balance is simply every bill and payment
 * dated before the period start, so outstanding amounts carry into the next FY by themselves.
 */

/** 'yy-yy' FY code for a start year (2026 -> '26-27'). */
function fyCode($startYear) {
    return sprintf('%02d-%02d', $startYear % 100, ($startYear + 1) % 100);
}

/** Start year of an FY code ('26-27' -> 2026), or null when malformed. */
function fyStartYear($fy) {
    return (preg_match('/^(\d{2})-(\d{2})$/', (string)$fy, $m) && (int)$m[2] === ((int)$m[1] + 1) % 100) ? 2000 + (int)$m[1] : null;
}

/**
 * Financial years offered in the header switcher, oldest first: from the company's first FY (setting fy_first,
 * default 25-26) to the later of the last FY the admin opened (setting fy_last) and five years after today's FY.
 */
function fyList() {
    $sys = fyStartYear(getFinancialYear(null, true));
    $first = fyStartYear(getSetting('fy_first', '25-26')) ?: 2025;
    $last = max($sys + 5, fyStartYear(getSetting('fy_last', '')) ?: 0);
    $out = [];
    for ($y = min($first, $sys); $y <= $last; $y++) $out[] = fyCode($y);
    return $out;
}

/** FY a user starts in after login: the company's current FY (setting fy_current) if set, else today's FY. */
function fyDefault() {
    $fy = getSetting('fy_current', '');
    return (fyStartYear($fy) && in_array($fy, fyList(), true)) ? $fy : getFinancialYear(null, true);
}

/** FY settings for the admin page: current, first, last, the list, and today's FY. */
function fyAdminInfo() {
    $list = fyList();
    return ['current' => fyDefault(), 'first' => $list[0], 'last' => $list[count($list) - 1], 'list' => $list,
            'system' => getFinancialYear(null, true), 'saved_current' => getSetting('fy_current', '')];
}

/**
 * Admin: save FY settings. $in: current (FY code, '' = follow today's date), add_next (true = open one more FY at the
 * end of the list). Returns fyAdminInfo().
 */
function fySaveSettings(PDO $pdo, array $in) {
    $save = function ($k, $v) use ($pdo) {
        $st = $pdo->prepare("SELECT id FROM settings WHERE setting_key = ?");
        $st->execute([$k]);
        if ($id = $st->fetchColumn()) $pdo->prepare("UPDATE settings SET setting_value = ? WHERE id = ?")->execute([$v, $id]);
        else $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)")->execute([$k, $v]);
    };
    $list = fyList();
    if (!empty($in['add_next'])) {
        $next = fyCode(fyStartYear(end($list)) + 1);
        $save('fy_last', $next);
        $list[] = $next;
    }
    if (array_key_exists('current', $in)) {
        $cur = trim((string)$in['current']);
        if ($cur !== '' && !in_array($cur, $list, true)) throw new Exception('Choose a financial year from the list.');
        $save('fy_current', $cur);
    }
    getSetting('__reload__'); // refresh the cached settings for this request
    if (function_exists('logActivity')) logActivity('fy_settings', 'settings', null, 'Financial year settings: current ' . ($in['current'] ?? '-') . (!empty($in['add_next']) ? ', opened ' . end($list) : ''));
    return fyAdminInfo();
}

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
