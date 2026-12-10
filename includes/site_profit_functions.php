<?php
/**
 * Site contribution (profit) for every site in one go, using exactly the rules of the per-site P&L
 * (modules/inventory/site_financials.php), so the ranking and a site's own P&L page show the same numbers:
 *   revenue   = invoice base amount: the site's booking lines on bookings with an approved tax invoice / quotation
 *               (GST not included). With a range, only the booking days inside it count, pro rata
 *               (a line without a period counts on its invoice date)
 *   costs     = co-vendor PO lines on the site, only once the vendor's tax invoice is approved by admin, valued as per
 *               that invoice (base amount), pro rata for the PO line days inside the range (no period: PO date)
 *             + vendor printing (rate x site sqft, created date), only when its PO's vendor invoice is approved and
 *               that PO has no line for the site (a PO line already is the cost, never both)
 *             + landlord rent of own (HA) sites, pro rata for the days in range
 *             + Flex Mounting cost on the site, only the part whose payment admin has approved (entry date)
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

/** Purchase orders whose cost counts: vendor tax invoice submitted and approved by admin, PO not cancelled. */
const SITE_COST_PO_WHERE = "po.vendor_invoice_approval_status = 'approved' AND po.status <> 'cancelled' AND po.approval_status = 'approved'";

/** Printing rate rows (alias vpr) that count: their PO's vendor invoice is approved and that PO has no line for the site (else the PO line is the cost). */
function siteCostPrintingWhere() {
    return "EXISTS (SELECT 1 FROM purchase_orders po WHERE po.po_number = vpr.po_number AND " . SITE_COST_PO_WHERE . "
                    AND NOT EXISTS (SELECT 1 FROM po_items pix WHERE pix.po_id = po.id AND pix.site_id = vpr.site_id))";
}

/**
 * PO lines that count as site cost (see SITE_COST_PO_WHERE), as a derived table `pi` with site_id, start_date, end_date,
 * po_id, created_at and cost = line cost scaled to the vendor invoice (invoice amount / PO total), i.e. the invoice's base amount.
 */
function siteCostPoLinesSql() {
    return "(SELECT pi.site_id, pi.start_date, pi.end_date, pi.po_id, po.created_at,
                    ROUND(pi.cost * CASE WHEN po.vendor_invoice_amount > 0 AND po.total_amount > 0 THEN po.vendor_invoice_amount / po.total_amount ELSE 1 END, 2) AS cost
             FROM po_items pi JOIN purchase_orders po ON po.id = pi.po_id
             WHERE " . SITE_COST_PO_WHERE . ") pi";
}

/**
 * Per site: SUM of $t.$col and COUNT(DISTINCT $countCol) over $from (tables). With a range, each line keeps only the days
 * of its period ($t.start_date..$t.end_date) inside the range, its amount scaled by those days (rounded per line, as on
 * the site P&L page); lines without a valid period count in full when $dateCol is inside the range.
 */
function siteSumByPeriod(PDO $pdo, $from_sql, $t, $col, $dateCol, $countCol, $from, $to) {
    if (!($from && $to)) {
        return $pdo->query("SELECT $t.site_id, COALESCE(SUM($t.$col), 0), COUNT(DISTINCT $countCol) FROM $from_sql GROUP BY 1")->fetchAll(PDO::FETCH_NUM);
    }
    $valid = "($t.start_date IS NOT NULL AND $t.end_date IS NOT NULL AND $t.start_date > '0000-00-00' AND $t.end_date >= $t.start_date)";
    $st = $pdo->prepare("SELECT $t.site_id,
            COALESCE(SUM(CASE WHEN $valid
                THEN ROUND($t.$col * (DATEDIFF(LEAST($t.end_date, ?), GREATEST($t.start_date, ?)) + 1) / (DATEDIFF($t.end_date, $t.start_date) + 1), 2)
                ELSE $t.$col END), 0),
            COUNT(DISTINCT $countCol)
        FROM $from_sql
        WHERE ($valid AND $t.start_date <= ? AND $t.end_date >= ?) OR (NOT $valid AND DATE($dateCol) BETWEEN ? AND ?)
        GROUP BY 1");
    $st->execute([$to, $from, $to, $from, $from, $to]);
    return $st->fetchAll(PDO::FETCH_NUM);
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
    // Revenue only from invoiced bookings (approved tax invoice or quotation); with a range, the booking days inside it
    foreach (siteSumByPeriod($pdo, "booking_items bi JOIN bookings b ON b.id = bi.booking_id JOIN partners c ON c.id = b.client_id
                    JOIN invoices i ON i.booking_id = b.id AND i.type = 'tax' AND i.approval_status = 'approved'",
                    'bi', 'amount', 'COALESCE(i.invoice_date, i.created_at)', 'b.id', $from, $to) as [$sid, $amt, $n]) {
        if (isset($rows[$sid])) { $rows[$sid]['revenue'] = floatval($amt); $rows[$sid]['bookings'] = intval($n); }
    }
    // Vendor PO cost only after the vendor's invoice is approved, as per that invoice
    foreach (siteSumByPeriod($pdo, siteCostPoLinesSql(), 'pi', 'cost', 'pi.created_at', 'pi.po_id', $from, $to) as [$sid, $amt]) {
        if (isset($rows[$sid])) $rows[$sid]['po_cost'] = floatval($amt);
    }
    // Booking purchase amounts are not a cost any more: only co-vendor POs count (booking_cost stays 0)
    // Vendor printing only when its PO's vendor invoice is approved
    foreach ($grab("SELECT vpr.site_id, COALESCE(SUM(vpr.rate_per_sqft), 0) FROM vendor_printing_rates vpr JOIN partners p ON p.id = vpr.vendor_id
                    WHERE " . siteCostPrintingWhere(), 'vpr.created_at') as [$sid, $rate]) {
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

/** First photo of each site (primary first; old sites may only have sites.image_url): [site_id => url]. */
function siteThumbs(PDO $pdo, array $siteIds) {
    $ids = array_values(array_filter(array_map('intval', $siteIds)));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $out = [];
    foreach ($pdo->query("SELECT site_id, filename FROM site_images WHERE site_id IN ($in) AND filename IS NOT NULL AND filename <> '' ORDER BY is_primary DESC, id DESC")->fetchAll(PDO::FETCH_NUM) as [$sid, $fn]) {
        if (!isset($out[$sid]) && is_file(__DIR__ . '/../uploads/sites/' . basename($fn))) $out[$sid] = BASE_URL . 'uploads/sites/' . rawurlencode(basename($fn));
    }
    foreach ($pdo->query("SELECT id, image_url FROM sites WHERE id IN ($in) AND image_url IS NOT NULL AND image_url <> ''")->fetchAll(PDO::FETCH_NUM) as [$sid, $url]) {
        if (!isset($out[$sid]) && !preg_match('#^(javascript|data):#i', $url)) $out[$sid] = preg_match('#^https?://#i', $url) ? $url : BASE_URL . ltrim($url, '/');
    }
    return $out;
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
