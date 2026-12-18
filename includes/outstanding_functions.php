<?php
/**
 * Client Outstanding Statement — only bills that still have a balance, for payment reminders.
 * Uses the same bills, payments and filters as modules/financials/partner_ledger.php (client view), so every
 * balance here matches the "Actual Balance" column there, and the net total matches the ledger's OUTSTANDING card:
 *   - tax invoices: invoices.approval_status = 'approved' for the client's bookings (+ active company filter)
 *   - printing / mounting bills: client_*_rates rows with is_final_invoice = 1 and approval_status = 'approved'
 *   - a bill's received amount = approved receivable payments whose invoice_id equals the bill id
 *   - receipts not tied to a listed bill (on account / advance) are shown as one deduction line
 */

/** Credit days from the client's payment terms ("30 days", "Net 45" → 30, 45); null if none given. */
function outstandingCreditDaysFromTerms($terms) {
    return preg_match('/(\d{1,3})/', (string)$terms, $m) ? (int)$m[1] : null;
}

/**
 * Vendor bills, same as the vendor view of partner_ledger.php:
 *   - purchase orders (not printing) that are approved AND whose vendor tax invoice is approved (+ company filter)
 *   - vendor printing POs (vendor_printing_rates grouped by PO number) in approved printing POs
 * A bill's paid amount = approved payable payments whose proposal_id equals the bill id.
 */
function outstandingVendorBills($pdo, $partnerId, $entityId) {
    $bills = [];
    $sql = "SELECT po.id,
                   COALESCE(NULLIF(po.vendor_invoice_no, ''), po.po_number) AS bill_no, po.po_number AS ref_no,
                   COALESCE(po.vendor_invoice_date, po.po_date) AS bill_date,
                   COALESCE(NULLIF(po.total_amount, 0), po.po_amount + COALESCE(po.cgst_amount,0) + COALESCE(po.sgst_amount,0) + COALESCE(po.igst_amount,0)) AS total,
                   po.po_amount AS base,
                   COALESCE((SELECT MIN(pi.start_date) FROM po_items pi WHERE pi.po_id = po.id), (SELECT bk.start_date FROM bookings bk WHERE bk.id = po.campaign_id)) AS period_from,
                   COALESCE((SELECT MAX(pi.end_date) FROM po_items pi WHERE pi.po_id = po.id), (SELECT bk.end_date FROM bookings bk WHERE bk.id = po.campaign_id)) AS period_to,
                   po.campaign_name, po.brand_name, 'Purchase Order' AS kind
            FROM purchase_orders po
            WHERE po.vendor_id = ? AND po.type != 'printing' AND po.approval_status = 'approved' AND po.vendor_invoice_approval_status = 'approved'"
         . ($entityId ? " AND po.entity_id = ?" : "");
    $stmt = $pdo->prepare($sql);
    $stmt->execute($entityId ? [$partnerId, $entityId] : [$partnerId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $bills[] = $r;

    $poFilter = $entityId
        ? "r.po_number IN (SELECT po_number FROM purchase_orders WHERE type = 'printing' AND approval_status = 'approved' AND vendor_invoice_approval_status = 'approved' AND entity_id = ?)"
        : "(r.po_number IS NULL OR r.po_number IN (SELECT po_number FROM purchase_orders WHERE type = 'printing' AND approval_status = 'approved' AND vendor_invoice_approval_status = 'approved'))";
    $stmt = $pdo->prepare("
        SELECT MIN(r.id) AS id,
               COALESCE(NULLIF(MAX(r.vendor_invoice_no), ''), r.po_number, CONCAT('RATE-', MIN(r.id))) AS bill_no,
               COALESCE(r.po_number, CONCAT('RATE-', MIN(r.id))) AS ref_no,
               COALESCE(MAX(r.vendor_invoice_date), DATE(MIN(r.created_at))) AS bill_date,
               SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 AS total,
               SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) AS base,
               NULL AS period_from, NULL AS period_to,
               MAX(r.campaign_name) AS campaign_name, MAX(r.brand_name) AS brand_name, 'Printing PO' AS kind
        FROM vendor_printing_rates r LEFT JOIN sites s ON r.site_id = s.id
        WHERE r.vendor_id = ? AND $poFilter
        GROUP BY COALESCE(r.po_number, r.id)");
    $stmt->execute($entityId ? [$partnerId, $entityId] : [$partnerId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $bills[] = $r;
    return $bills;
}

/** Backwards-compatible name for client statements. */
function getClientOutstandingStatement($pdo, $partnerId, $entityId, $creditDays, $asOf = null) {
    return getOutstandingStatement($pdo, $partnerId, 'client', $entityId, $creditDays, $asOf);
}

/**
 * Open bills for a client (receivable) or vendor (payable).
 * @return array ['bills' => [...open bills...], 'unallocated' => float, 'excess' => float, 'total_due' => float,
 *                'net_outstanding' => float, 'billed' => float, 'received' => float]
 */
// $periodFrom/$periodTo (optional, Y-m-d): also return 'period' => opening (b/f), billed, received and closing for that range
function getOutstandingStatement($pdo, $partnerId, $pType, $entityId, $creditDays, $asOf = null, $periodFrom = null, $periodTo = null) {
    $asOf = $asOf ?: date('Y-m-d');
    $isVendor = $pType === 'vendor';
    $bills = $isVendor ? outstandingVendorBills($pdo, $partnerId, $entityId) : [];

    if (!$isVendor) {
    // 1. Tax invoices (rental bookings); non-GST quotation bills are listed with kind 'Quotation'
    $qtnCol = (bool)$pdo->query("SHOW COLUMNS FROM invoices LIKE 'is_quotation'")->fetch();
    $sql = "SELECT i.id, i.invoice_number AS bill_no, DATE(COALESCE(i.invoice_date, i.created_at)) AS bill_date, i.total_amount AS total,
                   i.sub_total AS base, b.start_date AS period_from, b.end_date AS period_to, i.booking_id,
                   b.customer_po_no, b.customer_po_date,
                   b.campaign_name, b.brand_name, " . ($qtnCol ? "IF(i.is_quotation = 1, 'Quotation', 'Tax Invoice')" : "'Tax Invoice'") . " AS kind
            FROM invoices i JOIN bookings b ON i.booking_id = b.id
            WHERE b.client_id = ? AND i.approval_status = 'approved'" . ($entityId ? " AND i.entity_id = ?" : "");
    $stmt = $pdo->prepare($sql);
    $stmt->execute($entityId ? [$partnerId, $entityId] : [$partnerId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $bills[] = $r;

    // 2. Client printing and 3. mounting invoices (grouped exactly like the ledger)
    foreach (['client_printing_rates' => 'Printing Invoice', 'client_mounting_rates' => 'Mounting Invoice'] as $table => $kind) {
        $stmt = $pdo->prepare("
            SELECT MIN(r.id) AS id,
                   COALESCE(r.custom_invoice_number, r.po_number, CONCAT('INV-', MIN(r.id))) AS bill_no,
                   COALESCE(MIN(r.custom_invoice_date), DATE(MIN(r.created_at))) AS bill_date,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 AS total,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) AS base,
                   MIN(bk.start_date) AS period_from, MAX(bk.end_date) AS period_to,
                   COALESCE(NULLIF(MAX(r.customer_po_no), ''), MAX(bk.customer_po_no)) AS customer_po_no,
                   COALESCE(MAX(r.customer_po_date), MAX(bk.customer_po_date)) AS customer_po_date,
                   MAX(r.campaign_name) AS campaign_name, MAX(r.brand_name) AS brand_name, '$kind' AS kind
            FROM $table r LEFT JOIN sites s ON r.site_id = s.id LEFT JOIN bookings bk ON r.booking_id = bk.id
            WHERE r.client_id = ? AND r.is_final_invoice = 1 AND r.approval_status = 'approved'
            GROUP BY COALESCE(r.po_number, r.id)");
        $stmt->execute([$partnerId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $bills[] = $r;
    }
    } // end client bills

    // Approved payments (pending/rejected entries are not money moved). Clients link by invoice_id, vendors by proposal_id.
    $linkCol = $isVendor ? 'proposal_id' : 'invoice_id';
    // link_no = number of the bill the payment points at (to name it when that bill is not in the statement)
    $linkNo = $isVendor
        ? "(SELECT COALESCE(NULLIF(lp.vendor_invoice_no, ''), lp.po_number) FROM purchase_orders lp WHERE lp.id = p.proposal_id)"
        : "(SELECT li.invoice_number FROM invoices li WHERE li.id = p.invoice_id)";
    $sql = "SELECT p.id, p.$linkCol AS bill_link, p.amount, p.payment_date, p.payment_mode, p.transaction_id, p.notes, $linkNo AS link_no
            FROM payments p
            WHERE p.partner_id = ? AND p.type = ?
              AND (p.approval_status = 'approved' OR p.approval_status IS NULL OR p.approval_status = '')"
         . ($entityId ? " AND p.entity_id = ?" : "");
    $stmt = $pdo->prepare($sql);
    $params = [$partnerId, $isVendor ? 'payable' : 'receivable'];
    if ($entityId) $params[] = $entityId;
    $stmt->execute($params);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $paidByBill = [];
    $lastPaidOn = [];
    $received = 0.0;
    foreach ($payments as $p) {
        $received += (float)$p['amount'];
        if (!empty($p['bill_link'])) {
            $paidByBill[$p['bill_link']] = ($paidByBill[$p['bill_link']] ?? 0) + (float)$p['amount'];
            $lastPaidOn[$p['bill_link']] = max($lastPaidOn[$p['bill_link']] ?? '', (string)$p['payment_date']);
        }
    }

    $billIds = array_flip(array_map(fn($b) => $b['id'], $bills));
    // Itemised credits (they add up to 'credits'): receipts with no bill, receipts against a bill not in this statement, over-payments
    $creditItems = [];
    $clean = fn($v) => trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8'));
    foreach ($payments as $p) {
        if (!empty($p['bill_link']) && isset($billIds[$p['bill_link']])) continue;
        $creditItems[] = [
            'type' => empty($p['bill_link']) ? 'advance' : 'other_bill',
            'date' => $p['payment_date'], 'amount' => round((float)$p['amount'], 2),
            'mode' => $clean($p['payment_mode']), 'ref' => $clean($p['transaction_id']), 'note' => $clean($p['notes']),
            'bill_no' => empty($p['bill_link']) ? '' : ($clean($p['link_no']) ?: '#' . $p['bill_link']),
        ];
    }
    $unallocated = 0.0;                       // receipts not linked to any listed bill
    foreach ($paidByBill as $billId => $amt) if (!isset($billIds[$billId])) $unallocated += $amt;
    $unlinked = $received - array_sum($paidByBill);   // receipts with no invoice_id at all
    $unallocated += $unlinked;

    $billed = 0.0; $excess = 0.0; $open = [];
    $seenPaid = [];
    foreach ($bills as $b) {
        $total = round((float)$b['total'], 2);
        $billed += $total;
        // Same rule as the ledger: a bill gets every payment carrying its id (counted once per id)
        $paid = isset($seenPaid[$b['id']]) ? 0.0 : round($paidByBill[$b['id']] ?? 0, 2);
        $seenPaid[$b['id']] = true;
        $balance = round($total - $paid, 2);
        if ($balance < -0.009) {                                      // over-paid bill → credit
            $excess += -$balance;
            $creditItems[] = ['type' => 'excess', 'date' => $lastPaidOn[$b['id']] ?? null, 'amount' => -$balance, 'mode' => '', 'ref' => '',
                              'note' => '', 'bill_no' => $b['bill_no'], 'bill_total' => $total, 'bill_paid' => $paid];
            continue;
        }
        if ($balance <= 0.009) continue;                             // settled → not in the statement
        $days = $creditDays;
        $due = date('Y-m-d', strtotime($b['bill_date'] . " +$days days"));
        $overdue = (int)floor((strtotime($asOf) - strtotime($due)) / 86400);
        // Taxable value + GST; GST is the remainder so base + GST always equals the bill total
        $base = round((float)($b['base'] ?? 0), 2);
        if ($base <= 0 || $base > $total) $base = $total;
        $open[] = ['base' => $base, 'gst' => round($total - $base, 2)] + $b + ['total' => $total, 'received' => $paid, 'balance' => $balance, 'due_date' => $due, 'overdue_days' => max(0, $overdue)];
    }
    usort($open, fn($a, $b) => strcmp($a['bill_date'], $b['bill_date']) ?: strcmp((string)$a['bill_no'], (string)$b['bill_no']));

    usort($creditItems, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']));

    $period = null;
    if ($periodFrom || $periodTo) {
        $period = ['opening' => 0.0, 'billed' => 0.0, 'received' => 0.0];
        $slot = function ($d) use ($periodFrom, $periodTo) {
            $d = substr((string)$d, 0, 10);
            if ($periodFrom && $d < $periodFrom) return 'opening';
            if ($periodTo && $d > $periodTo) return null;
            return 'in';
        };
        foreach ($bills as $b) {
            $k = $slot($b['bill_date']);
            if ($k === 'opening') $period['opening'] += (float)$b['total']; elseif ($k) $period['billed'] += (float)$b['total'];
        }
        foreach ($payments as $p) {
            $k = $slot($p['payment_date']);
            if ($k === 'opening') $period['opening'] -= (float)$p['amount']; elseif ($k) $period['received'] += (float)$p['amount'];
        }
        $period = array_map(fn($v) => round($v, 2), $period);
        $period['closing'] = round($period['opening'] + $period['billed'] - $period['received'], 2);
    }

    $totalDue = round(array_sum(array_column($open, 'balance')), 2);
    $credits = round($unallocated + $excess, 2);
    return [
        'bills' => $open,
        'credit_items' => $creditItems,
        'billed' => round($billed, 2),
        'received' => round($received, 2),
        'total_due' => $totalDue,
        'unallocated' => round($unallocated, 2),
        'excess' => round($excess, 2),
        'credits' => $credits,
        'net_outstanding' => round($totalDue - $credits, 2),
        'period' => $period,
    ];
}
