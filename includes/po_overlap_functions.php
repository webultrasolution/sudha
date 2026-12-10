<?php
/**
 * Duplicate vendor PO guard for traded (TA) sites.
 *
 * A traded site is rented from its vendor for a period, so a second rental PO for the same site
 * and an overlapping period usually means it is being paid for twice. Before a PO is saved the
 * screens call this check and warn (the user may still continue):
 *   - same client  -> almost certainly a duplicate PO
 *   - other client -> the site is already rented for those dates (double booking)
 * Printing POs, cancelled POs and rejected POs are ignored.
 */

/**
 * @param array $items       [['site_id' => int, 'start_date' => 'Y-m-d', 'end_date' => 'Y-m-d'], ...]
 * @param int|null $clientId client of the PO being raised (null when unknown, e.g. direct vendor PO)
 * @param int[] $excludePoIds POs to ignore (the PO being re-synced itself)
 * @return array rows: po_id, po_number, site_id, site_code, site_name, start_date, end_date,
 *               client_name, vendor_name, booking_id, same_client (bool)
 */
function findOverlappingVendorPOs(PDO $pdo, array $items, $clientId = null, array $excludePoIds = []) {
    $clientId = $clientId ? (int)$clientId : null;
    $exclude = array_values(array_filter(array_map('intval', $excludePoIds)));
    $sql = "SELECT po.id AS po_id, po.po_number, po.approval_status, po.campaign_id AS booking_id,
                   pi.site_id, s.site_code, s.name AS site_name, pi.start_date, pi.end_date,
                   COALESCE(po.customer_id, b.client_id) AS client_id, c.name AS client_name, v.name AS vendor_name
            FROM po_items pi
            JOIN purchase_orders po ON po.id = pi.po_id
            JOIN sites s ON s.id = pi.site_id AND s.owner_type = 'TA'
            LEFT JOIN bookings b ON b.id = po.campaign_id
            LEFT JOIN partners c ON c.id = COALESCE(po.customer_id, b.client_id)
            LEFT JOIN partners v ON v.id = po.vendor_id
            WHERE pi.site_id = ?
              AND pi.start_date IS NOT NULL AND pi.end_date IS NOT NULL
              AND pi.start_date <= ? AND pi.end_date >= ?
              AND po.type <> 'printing'
              AND COALESCE(po.status, '') <> 'cancelled'
              AND COALESCE(po.approval_status, '') <> 'rejected'"
         . ($exclude ? " AND po.id NOT IN (" . implode(',', $exclude) . ")" : "");
    $st = $pdo->prepare($sql);

    $out = [];
    foreach ($items as $it) {
        $sid = (int)($it['site_id'] ?? 0);
        $from = $it['start_date'] ?? null;
        $to = $it['end_date'] ?? null;
        if (!$sid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to)) continue;
        if ($from > $to) [$from, $to] = [$to, $from];
        $st->execute([$sid, $to, $from]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $r['po_id'] . '-' . $r['site_id'];
            if (isset($out[$key])) continue;
            $r['po_number'] = $r['po_number'] !== null && $r['po_number'] !== '' ? $r['po_number'] : ('Draft PO #' . $r['po_id']);
            $r['same_client'] = $clientId && (int)$r['client_id'] === $clientId;
            unset($r['client_id']);
            $out[$key] = $r;
        }
    }
    $rows = array_values($out);
    usort($rows, fn($a, $b) => ($b['same_client'] <=> $a['same_client']) ?: strcmp($a['site_code'], $b['site_code']));
    return $rows;
}

/**
 * Overlaps for re-syncing the PO of one booking's vendor (booking page "Generate PO"):
 * the vendor's sites on that booking, the booking's client, ignoring that booking's own PO for the vendor.
 */
function findOverlapsForBookingPO(PDO $pdo, $bookingId, $vendorId) {
    $st = $pdo->prepare("SELECT client_id, start_date, end_date FROM bookings WHERE id = ?");
    $st->execute([(int)$bookingId]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b) return [];
    $st = $pdo->prepare("SELECT bi.site_id, bi.start_date, bi.end_date FROM booking_items bi JOIN sites s ON s.id = bi.site_id
                         WHERE bi.booking_id = ? AND s.vendor_id = ?");
    $st->execute([(int)$bookingId, (int)$vendorId]);
    $items = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sd = ($r['start_date'] && $r['start_date'] !== '0000-00-00') ? $r['start_date'] : $b['start_date'];
        $ed = ($r['end_date'] && $r['end_date'] !== '0000-00-00') ? $r['end_date'] : $b['end_date'];
        $items[] = ['site_id' => $r['site_id'], 'start_date' => $sd, 'end_date' => $ed];
    }
    $st = $pdo->prepare("SELECT id FROM purchase_orders WHERE campaign_id = ? AND vendor_id = ?");
    $st->execute([(int)$bookingId, (int)$vendorId]);
    return findOverlappingVendorPOs($pdo, $items, $b['client_id'], $st->fetchAll(PDO::FETCH_COLUMN));
}
