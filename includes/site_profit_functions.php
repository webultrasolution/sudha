<?php
/**
 * Site contribution (profit) for every site in one go, using exactly the rules of the per-site P&L
 * (modules/inventory/site_financials.php), so the ranking and a site's own P&L page show the same numbers:
 *   revenue   = invoice base amount: the site's booking lines on bookings with an approved tax invoice / quotation
 *               (invoice date in range; GST not included)
 *   costs     = co-vendor PO lines on the site, base amount (PO created date) + vendor printing POs (rate x site sqft, created date)
 *             + landlord rent of own (HA) sites, pro rata for the days in range
 *             + Flex Mounting cost on the site (approved entries, entry date)
 *   profit    = revenue - costs; margin = profit / revenue
 * Dates are 'Y-m-d' or null (null = all time; rent then runs up to today, as on the site page).
 */
include_once __DIR__ . '/landlord_functions.php';

/**
 * Vendor cost of traded (TA) site bookings that have no vendor PO yet: the purchase amount typed on the booking line.
 * A line counts as covered when a PO line exists for the same site and either the same booking or overlapping dates,
 * so a PO and the booking's purchase amount are never both counted. Own (HA) sites are left out (their cost is rent).
 * Range is on the booking created date, like revenue. Returns rows: site_id, booking_id, client_name, amount, start_date, end_date, created_at.
 */
function siteBookingCostsWithoutPO(PDO $pdo, $from = null, $to = null, $siteId = null) {
    $sql = "SELECT bi.site_id, b.id AS booking_id, c.name AS client_name, bi.purchase_amount AS amount,
                   COALESCE(bi.start_date, b.start_date) AS start_date, COALESCE(bi.end_date, b.end_date) AS end_date, b.created_at
            FROM booking_items bi
            JOIN bookings b ON b.id = bi.booking_id
            JOIN partners c ON c.id = b.client_id
            JOIN sites s ON s.id = bi.site_id
            WHERE s.owner_type = 'TA' AND bi.purchase_amount > 0 AND b.status != 'cancelled'
              AND NOT EXISTS (
                  SELECT 1 FROM po_items pi JOIN purchase_orders po ON po.id = pi.po_id
                  WHERE pi.site_id = bi.site_id
                    AND (po.campaign_id = b.id
                         OR (pi.start_date <= COALESCE(bi.end_date, b.end_date) AND pi.end_date >= COALESCE(bi.start_date, b.start_date))))";
    $params = [];
    if ($siteId) { $sql .= " AND bi.site_id = ?"; $params[] = $siteId; }
    if ($from && $to) { $sql .= " AND DATE(b.created_at) BETWEEN ? AND ?"; $params[] = $from; $params[] = $to; }
    $st = $pdo->prepare($sql . " ORDER BY b.created_at DESC");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function getSiteContributions(PDO $pdo, $from = null, $to = null, $ownerType = null, $q = '') {
    $range = ($from && $to);
    $sites = $pdo->query("SELECT s.id, s.site_code, s.name, s.location, s.city, s.district, s.type, s.owner_type, s.width, s.height, s.sqft, p.name AS vendor_name
                          FROM sites s LEFT JOIN partners p ON p.id = s.vendor_id")->fetchAll(PDO::FETCH_ASSOC);
    $rows = [];
    foreach ($sites as $s) {
        $rows[$s['id']] = $s + ['revenue' => 0.0, 'bookings' => 0, 'po_cost' => 0.0, 'booking_cost' => 0.0, 'printing_cost' => 0.0, 'rent' => 0.0, 'mounting_cost' => 0.0];
    }

    $grab = function ($sql, $dateCol) use ($pdo, $range, $from, $to) {
        $st = $pdo->prepare($sql . ($range ? " AND DATE($dateCol) BETWEEN ? AND ?" : "") . " GROUP BY 1");
        $st->execute($range ? [$from, $to] : []);
        return $st->fetchAll(PDO::FETCH_NUM);
    };
    // Revenue only from invoiced bookings (approved tax invoice or quotation), on the invoice date
    foreach ($grab("SELECT bi.site_id, COALESCE(SUM(bi.amount), 0), COUNT(DISTINCT b.id) FROM booking_items bi JOIN bookings b ON b.id = bi.booking_id JOIN partners c ON c.id = b.client_id
                    JOIN invoices i ON i.booking_id = b.id AND i.type = 'tax' AND i.approval_status = 'approved' WHERE 1=1", 'COALESCE(i.invoice_date, i.created_at)') as [$sid, $amt, $n]) {
        if (isset($rows[$sid])) { $rows[$sid]['revenue'] = floatval($amt); $rows[$sid]['bookings'] = intval($n); }
    }
    foreach ($grab("SELECT pi.site_id, COALESCE(SUM(pi.cost), 0) FROM po_items pi JOIN purchase_orders po ON po.id = pi.po_id JOIN partners v ON v.id = po.vendor_id WHERE 1=1", 'po.created_at') as [$sid, $amt]) {
        if (isset($rows[$sid])) $rows[$sid]['po_cost'] = floatval($amt);
    }
    // Booking purchase amounts are not a cost any more: only co-vendor POs count (booking_cost stays 0)
    foreach ($grab("SELECT vpr.site_id, COALESCE(SUM(vpr.rate_per_sqft), 0) FROM vendor_printing_rates vpr JOIN partners p ON p.id = vpr.vendor_id WHERE 1=1", 'vpr.created_at') as [$sid, $rate]) {
        if (isset($rows[$sid])) $rows[$sid]['printing_cost'] = floatval($rate) * floatval($rows[$sid]['width']) * floatval($rows[$sid]['height']);
    }
    foreach (landlordRentForPeriod($pdo, $from ?: null, $to ?: null)['rows'] as $r) {
        $sid = $r['site_id'];
        if (isset($rows[$sid]) && $rows[$sid]['owner_type'] === 'HA') $rows[$sid]['rent'] += floatval($r['share']);
    }
    try {
        include_once __DIR__ . '/mounting_functions.php';
        foreach (getMountingCostBySite($pdo, $from ?: null, $to ?: null) as $sid => $amt) {
            if (isset($rows[$sid])) $rows[$sid]['mounting_cost'] = floatval($amt);
        }
    } catch (PDOException $e) {
        // Flex Mounting tables not migrated on this database
    }

    $out = [];
    $q = mb_strtolower(trim((string)$q));
    foreach ($rows as $r) {
        if ($ownerType && $r['owner_type'] !== $ownerType) continue;
        if ($q !== '' && strpos(mb_strtolower($r['site_code'] . ' ' . $r['name'] . ' ' . $r['location'] . ' ' . $r['city']), $q) === false) continue;
        $r['cost'] = round($r['po_cost'] + $r['booking_cost'] + $r['printing_cost'] + $r['rent'] + $r['mounting_cost'], 2);
        $r['revenue'] = round($r['revenue'], 2);
        $r['profit'] = round($r['revenue'] - $r['cost'], 2);
        $r['margin'] = $r['revenue'] > 0 ? round($r['profit'] / $r['revenue'] * 100, 1) : null;
        // Profit on cost (same as the booking page's margin): can exceed 100%. No cost -> null.
        $r['markup'] = $r['cost'] > 0 ? round($r['profit'] / $r['cost'] * 100, 1) : null;
        $r['active'] = ($r['revenue'] > 0 || $r['cost'] > 0);
        $out[] = $r;
    }
    // Highest contribution first; ties by revenue, then code
    usort($out, fn($a, $b) => ($b['profit'] <=> $a['profit']) ?: ($b['revenue'] <=> $a['revenue']) ?: strcmp($a['site_code'], $b['site_code']));
    return $out;
}

/**
 * Top N sites of one ownership type (HA = own, TA = traded) that had any revenue or cost in the range,
 * highest profit-on-cost margin first; sites with no cost recorded come next, loss-making sites last.
 */
function getTopSites(PDO $pdo, $ownerType, $limit = 10, $from = null, $to = null) {
    $rows = array_values(array_filter(getSiteContributions($pdo, $from, $to, $ownerType), fn($r) => $r['active']));
    return array_slice(sortSitesByMarkup($rows), 0, $limit);
}

/** Profitable sites by profit-on-cost margin (highest first), then sites with no cost recorded (by profit), then loss-making sites. */
function sortSitesByMarkup(array $rows) {
    $group = fn($r) => $r['markup'] === null ? 1 : ($r['markup'] >= 0 ? 0 : 2);
    usort($rows, fn($a, $b) => ($group($a) <=> $group($b))
        ?: (($b['markup'] ?? 0) <=> ($a['markup'] ?? 0))
        ?: ($b['profit'] <=> $a['profit'])
        ?: strcmp($a['site_code'], $b['site_code']));
    return $rows;
}
