<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
include_once __DIR__ . '/../../includes/fy_functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$activeEntityId = $_SESSION['active_entity_id'] ?? null;

header('Content-Type: application/json; charset=utf-8');

try {
    $partner_id = isset($_GET['partner_id']) ? intval($_GET['partner_id']) : 0;
    if (!$partner_id) {
        throw new Exception("Invalid Partner ID.");
    }

    $token = $_GET['token'] ?? '';
    $isValidToken = ($partner_id && $token && $token === md5($partner_id . 'sudha_statement_secret_2026'));

    if (!$isValidToken) {
        requirePermission('financials', 'view');
    }

    $stmt = $pdo->prepare("SELECT * FROM partners WHERE id = ?");
    $stmt->execute([$partner_id]);
    $partner = $stmt->fetch();
    if (!$partner) {
        throw new Exception("Partner not found.");
    }

    $pType       = $partner['type'];
    $partnerName = $partner['name'];
    $fromDate    = $_GET['from_date'] ?? '';
    $toDate      = $_GET['to_date']   ?? '';
    $campaign    = $_GET['campaign']  ?? '';

    $company = resolveCompanyDetails($activeEntityId);

    $ledger = [];

    if ($pType === 'client') {
        // 1. Fetch Invoices
        $invSql = "
            SELECT i.id, COALESCE(i.invoice_date, DATE(i.created_at)) as date, CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci as ref,
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci as remark,
                   i.sub_total as base_amt, (i.cgst + i.sgst + i.igst) as tax_amt, i.total_amount as total_amt,
                   i.total_amount as debit, 0 as credit,
                   CONVERT(b.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci as campaign_name,
                   CONVERT(b.brand_name USING utf8mb4) COLLATE utf8mb4_unicode_ci as brand_name,
                   CONVERT(CASE WHEN b.confirmation_type = 'email' THEN 'Email Conf' ELSE b.customer_po_no END USING utf8mb4) COLLATE utf8mb4_unicode_ci as po_number,
                   CASE WHEN b.confirmation_type = 'email' THEN b.email_date ELSE b.customer_po_date END as po_date,
                   'Invoice' as entry_type,
                   'Renting' as service_type,
                   b.start_date, b.end_date, i.booking_id,
                   CONVERT(b.customer_po_file USING utf8mb4) COLLATE utf8mb4_unicode_ci as customer_po_file
            FROM invoices i
            JOIN bookings b ON i.booking_id = b.id
            WHERE b.client_id = ? AND i.approval_status = 'approved'" . ($activeEntityId ? " AND i.entity_id = ?" : "") . "
        ";
        
        $invParams = [$partner_id];
        if ($activeEntityId) {
            $invParams[] = $activeEntityId;
        }
        
        $stmtInv = $pdo->prepare($invSql);
        $stmtInv->execute($invParams);
        foreach ($stmtInv->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Services and their own dates, as printed on the invoice
            $r['service_periods'] = bookingServicePeriods($pdo, $r['booking_id'], $r['start_date'], $r['end_date']);
            $r['service_type'] = bookingServiceNames($r['service_periods']) ?: $r['service_type'];
            $ledger[] = $r;
        }

        // 2. Client printing rates
        $stmtPR = $pdo->prepare("
            SELECT MIN(r.id) as id, COALESCE(MIN(r.custom_invoice_date), DATE(MIN(r.created_at))) as date,
                   COALESCE(CONVERT(r.custom_invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(r.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(CONCAT('RATE-', MIN(r.id)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) as ref,
                   COALESCE(MIN(r.custom_invoice_date), DATE(MIN(r.created_at))) as ref_date,
                   '' as remark,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) as base_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 0.18 as tax_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as total_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as debit,
                   0 as credit, 
                   CONVERT(MAX(r.campaign_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as campaign_name,
                   CONVERT(MAX(r.brand_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as brand_name,
                   CONVERT(MAX(r.customer_po_no) USING utf8mb4) COLLATE utf8mb4_unicode_ci as po_number,
                   MAX(r.customer_po_date) as po_date,
                   'Printing Invoice' as entry_type,
                   'Printing' as service_type,
                   MIN(b.start_date) as start_date, MIN(b.end_date) as end_date,
                   CONVERT(MAX(r.attachments) USING utf8mb4) COLLATE utf8mb4_unicode_ci as customer_po_file
            FROM client_printing_rates r
            LEFT JOIN sites s ON r.site_id = s.id
            LEFT JOIN bookings b ON r.booking_id = b.id
            WHERE r.client_id = ? AND r.is_final_invoice = 1 AND r.approval_status = 'approved' " . ($activeEntityId ? " AND b.entity_id = ?" : "") . "
            GROUP BY COALESCE(r.po_number, r.id)
        ");
        $prParams = [$partner_id];
        if ($activeEntityId) {
            $prParams[] = $activeEntityId;
        }
        $stmtPR->execute($prParams);
        foreach ($stmtPR->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ledger[] = $r;
        }

        // 3. Client mounting rates
        $stmtMR = $pdo->prepare("
            SELECT MIN(m.id) as id, COALESCE(MIN(m.custom_invoice_date), DATE(MIN(m.created_at))) as date,
                   COALESCE(CONVERT(m.custom_invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(m.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(CONCAT('CMI-', MIN(m.id)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) as ref,
                   COALESCE(MIN(m.custom_invoice_date), DATE(MIN(m.created_at))) as ref_date,
                   '' as remark,
                   SUM(m.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) as base_amt,
                   SUM(m.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 0.18 as tax_amt,
                   SUM(m.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as total_amt,
                   SUM(m.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as debit,
                   0 as credit, 
                   CONVERT(MAX(m.campaign_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as campaign_name,
                   CONVERT(MAX(m.brand_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as brand_name,
                   CONVERT(MAX(m.customer_po_no) USING utf8mb4) COLLATE utf8mb4_unicode_ci as po_number,
                   MAX(m.customer_po_date) as po_date,
                   'Mounting Invoice' as entry_type,
                   'Mounting' as service_type,
                   MIN(b.start_date) as start_date, MIN(b.end_date) as end_date,
                   CONVERT(MAX(m.attachments) USING utf8mb4) COLLATE utf8mb4_unicode_ci as customer_po_file
            FROM client_mounting_rates m
            LEFT JOIN sites s ON m.site_id = s.id
            LEFT JOIN bookings b ON m.booking_id = b.id
            WHERE m.client_id = ? AND m.is_final_invoice = 1 AND m.approval_status = 'approved' " . ($activeEntityId ? " AND b.entity_id = ?" : "") . "
            GROUP BY COALESCE(m.po_number, m.id)
        ");
        $mrParams = [$partner_id];
        if ($activeEntityId) {
            $mrParams[] = $activeEntityId;
        }
        $stmtMR->execute($mrParams);
        foreach ($stmtMR->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ledger[] = $r;
        }

    } else {
        // Vendor Logic
        $poSql = "
            SELECT po.id, COALESCE(po.vendor_invoice_date, po.po_date) as date, CONVERT(po.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci as ref, 
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci as remark,
                   CASE 
                       WHEN COALESCE(po.total_amount, 0) > 0 THEN ROUND(po.vendor_invoice_amount * (po.po_amount / po.total_amount), 2)
                       ELSE po.vendor_invoice_amount
                   END as base_amt,
                   CASE 
                       WHEN COALESCE(po.total_amount, 0) > 0 THEN ROUND(po.vendor_invoice_amount * ((po.cgst_amount + po.sgst_amount + po.igst_amount) / po.total_amount), 2)
                       ELSE 0
                   END as tax_amt, 
                   po.vendor_invoice_amount as total_amt, 
                   po.vendor_invoice_amount as debit, 
                   0 as credit, 
                   CONVERT(po.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci as campaign_name,
                   CONVERT(po.brand_name USING utf8mb4) COLLATE utf8mb4_unicode_ci as brand_name,
                   CONVERT(po.vendor_invoice_no USING utf8mb4) COLLATE utf8mb4_unicode_ci as po_number,
                   po.vendor_invoice_date as po_date,
                   'Vendor Invoice' as entry_type,
                   CASE WHEN po.type = 'printing' THEN 'Printing' ELSE 'Renting' END as service_type,
                   COALESCE(b.start_date, poi.min_start) as start_date, COALESCE(b.end_date, poi.max_end) as end_date,
                   CONVERT((SELECT GROUP_CONCAT(CONCAT('uploads/pos/', filename) SEPARATOR '||') FROM po_attachments WHERE po_id = po.id) USING utf8mb4) COLLATE utf8mb4_unicode_ci as customer_po_file
            FROM purchase_orders po
            LEFT JOIN bookings b ON po.campaign_id = b.id
            LEFT JOIN (SELECT po_id, MIN(start_date) as min_start, MAX(end_date) as max_end FROM po_items GROUP BY po_id) poi ON po.id = poi.po_id
            WHERE po.vendor_id = ? AND po.type != 'printing' AND po.vendor_invoice_approval_status = 'approved'" . ($activeEntityId ? " AND po.entity_id = ?" : "") . "
        ";
        
        $poParams = [$partner_id];
        if ($activeEntityId) {
            $poParams[] = $activeEntityId;
        }

        $stmtPO = $pdo->prepare($poSql);
        $stmtPO->execute($poParams);
        foreach ($stmtPO->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['ref_date'] = $r['date'];
            $ledger[] = $r;
        }

        // Vendor printing rates
        $prSql = "
            SELECT MIN(r.id) as id, COALESCE(MAX(r.vendor_invoice_date), DATE(MIN(r.created_at))) as date, 
                   COALESCE(CONVERT(r.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(CONCAT('RATE-', MIN(r.id)) USING utf8mb4) COLLATE utf8mb4_unicode_ci) as ref,
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci as remark,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) as base_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 0.18 as tax_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as total_amt,
                   SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) * 1.18 as debit,
                   0 as credit,
                   CONVERT(MAX(r.campaign_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as campaign_name,
                   CONVERT(MAX(r.brand_name) USING utf8mb4) COLLATE utf8mb4_unicode_ci as brand_name,
                   CONVERT(MAX(r.vendor_invoice_no) USING utf8mb4) COLLATE utf8mb4_unicode_ci as po_number,
                   MAX(r.vendor_invoice_date) as po_date,
                   'Vendor Invoice' as entry_type,
                   'Printing' as service_type,
                   COALESCE(MIN(b.start_date), MIN(poi.min_start)) as start_date, COALESCE(MIN(b.end_date), MAX(poi.max_end)) as end_date,
                   CONVERT(COALESCE((SELECT GROUP_CONCAT(CONCAT('uploads/pos/', filename) SEPARATOR '||') FROM po_attachments WHERE po_id = po.id), MAX(r.attachments)) USING utf8mb4) COLLATE utf8mb4_unicode_ci as customer_po_file
            FROM vendor_printing_rates r
            LEFT JOIN sites s ON r.site_id = s.id
            LEFT JOIN purchase_orders po ON r.po_number = po.po_number
            LEFT JOIN bookings b ON po.campaign_id = b.id
            LEFT JOIN (SELECT po_id, MIN(start_date) as min_start, MAX(end_date) as max_end FROM po_items GROUP BY po_id) poi ON po.id = poi.po_id
            WHERE r.vendor_id = ? AND " . ($activeEntityId 
                ? "r.po_number IN (SELECT po_number FROM purchase_orders WHERE type = 'printing' AND approval_status = 'approved' AND vendor_invoice_approval_status = 'approved' AND entity_id = ?)" 
                : "(r.po_number IS NULL OR r.po_number IN (SELECT po_number FROM purchase_orders WHERE type = 'printing' AND approval_status = 'approved' AND vendor_invoice_approval_status = 'approved'))"
            ) . "
            GROUP BY COALESCE(r.po_number, r.id)
        ";

        $prParams = [$partner_id];
        if ($activeEntityId) {
            $prParams[] = $activeEntityId;
        }
        $stmtPR = $pdo->prepare($prSql);
        $stmtPR->execute($prParams);
        foreach ($stmtPR->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['ref_date'] = $r['date'];
            $ledger[] = $r;
        }
    }

    // 3. Fetch Payments
    $dbType = ($pType == 'client') ? 'receivable' : 'payable';
    $paySql = "
        SELECT p.id, p.payment_date as date, p.transaction_id as ref,
               p.notes as remark,
               p.amount as base_amt, 0 as tax_amt, p.amount as total_amt,
               0 as debit, p.amount as credit, 
               COALESCE(
                   CASE 
                       WHEN p.type = 'payable' THEN COALESCE(CONVERT(po.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(vpr.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci)
                       ELSE COALESCE(CONVERT(b.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(prop.campaign_name USING utf8mb4) COLLATE utf8mb4_unicode_ci)
                   END,
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci
               ) as campaign_name,
               COALESCE(
                   CASE 
                       WHEN p.type = 'payable' THEN COALESCE(CONVERT(po.brand_name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(vpr.brand_name USING utf8mb4) COLLATE utf8mb4_unicode_ci)
                       ELSE CONVERT(b.brand_name USING utf8mb4) COLLATE utf8mb4_unicode_ci
                   END,
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci
               ) as brand_name,
               COALESCE(
                   CASE 
                       WHEN p.type = 'payable' THEN COALESCE(CONVERT(po.vendor_invoice_no USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(vpr.vendor_invoice_no USING utf8mb4) COLLATE utf8mb4_unicode_ci)
                       ELSE CONVERT(CASE WHEN b.confirmation_type = 'email' THEN 'Email Conf' ELSE b.customer_po_no END USING utf8mb4) COLLATE utf8mb4_unicode_ci
                   END,
                   CONVERT('' USING utf8mb4) COLLATE utf8mb4_unicode_ci
               ) as po_number,
               COALESCE(
                   CASE 
                       WHEN p.type = 'payable' THEN COALESCE(po.vendor_invoice_date, vpr.vendor_invoice_date)
                       ELSE (CASE WHEN b.confirmation_type = 'email' THEN b.email_date ELSE b.customer_po_date END)
                   END,
                   NULL
               ) as po_date,
               p.invoice_id, p.proposal_id, i.booking_id,
               CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci as invoice_number,
               COALESCE(CONVERT(po.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(vpr.po_number USING utf8mb4) COLLATE utf8mb4_unicode_ci) as po_number_linked,
               p.approval_status,
               CASE 
                   WHEN p.type = 'receivable' THEN 
                       CASE WHEN i.type = 'printing' THEN 'Printing' ELSE 'Renting' END
                   WHEN p.type = 'payable' THEN
                       CASE 
                           WHEN po.id IS NOT NULL THEN CASE WHEN po.type = 'printing' THEN 'Printing' ELSE 'Renting' END
                           WHEN vpr.id IS NOT NULL THEN 'Printing'
                           ELSE 'Renting'
                       END
                   ELSE 'Renting'
               END as service_type,
               NULL as start_date, NULL as end_date
        FROM payments p
        LEFT JOIN invoices i ON (p.type = 'receivable' AND p.invoice_id = i.id)
        LEFT JOIN bookings b ON i.booking_id = b.id
        LEFT JOIN proposals prop ON (p.type = 'receivable' AND p.proposal_id = prop.id)
        LEFT JOIN purchase_orders po ON (p.type = 'payable' AND p.proposal_id = po.id AND po.vendor_id = p.partner_id)
        LEFT JOIN vendor_printing_rates vpr ON (p.type = 'payable' AND po.id IS NULL AND p.proposal_id = vpr.id AND vpr.vendor_id = p.partner_id)
        WHERE p.partner_id = ? AND p.type = ? AND p.approval_status = 'approved'" . ($activeEntityId ? " AND p.entity_id = ?" : "");

    $payParams = [$partner_id, $dbType];
    if ($activeEntityId) {
        $payParams[] = $activeEntityId;
    }

    $stmtPay = $pdo->prepare($paySql);
    $stmtPay->execute($payParams);
    $payments = $stmtPay->fetchAll(PDO::FETCH_ASSOC);

    foreach ($payments as $pay) {
        if (!empty($pay['booking_id'])) $pay['service_type'] = bookingServiceNames(bookingServicePeriods($pdo, $pay['booking_id'])) ?: $pay['service_type'];
        $pay['entry_type'] = ($pType == 'client') ? 'Payment Received' : 'Payment Made';
        $pay['ref_date'] = $pay['date'];
        $pay['debit'] = 0;
        $pay['credit'] = $pay['total_amt'];
        $ledger[] = $pay;
    }

    // Sort by date
    usort($ledger, fn($a,$b) => strtotime($a['date']) - strtotime($b['date']));

    // Campaign filter first, then the statement period: rows dated before from_date are carried in
    // as the opening balance (b/f) instead of being dropped, so the closing balance stays correct.
    if ($campaign) {
        $ledger = array_filter($ledger, function($r) use ($campaign) {
            $parts = [];
            if (!empty($r['campaign_name'])) $parts[] = trim($r['campaign_name']);
            if (!empty($r['brand_name'])) $parts[] = trim($r['brand_name']);
            return strcasecmp(implode(' / ', $parts), $campaign) === 0;
        });
    }
    $openingBalance = 0;
    if ($fromDate || $toDate) {
        $periodSplit = splitLedgerByPeriod(array_values($ledger), $fromDate ?: null, $toDate ?: null,
            fn($r) => $r['date'] ?? '',
            fn($r) => (stripos($r['entry_type'] ?? '', 'Payment') !== false ? -1 : 1) * (float)($r['total_amt'] ?? 0));
        $openingBalance = $periodSplit['opening'];
        $ledger = $periodSplit['entries'];
    }

    // Group linked payments
    $parents = [];
    $paymentsList = [];
    $unlinkedPayments = [];
    $groupedPayments = [];
    $parentsMap = [];

    foreach ($ledger as $item) {
        $isPayment = (stripos($item['entry_type'] ?? '', 'Payment') !== false);
        if ($isPayment) {
            $paymentsList[] = $item;
        } else {
            $parents[] = $item;
            $key = ($pType === 'client') ? 'invoice_' . $item['id'] : 'po_' . $item['id'];
            $parentsMap[$key] = true;
        }
    }

    usort($parents, function($a, $b) {
        return strtotime($a['date']) - strtotime($b['date']);
    });

    foreach ($paymentsList as $pay) {
        $parentKey = null;
        if ($pType === 'client' && !empty($pay['invoice_id'])) {
            $parentKey = 'invoice_' . $pay['invoice_id'];
        } elseif ($pType === 'vendor' && !empty($pay['proposal_id'])) {
            $parentKey = 'po_' . $pay['proposal_id'];
        }

        if ($parentKey && isset($parentsMap[$parentKey])) {
            $groupedPayments[$parentKey][] = $pay;
        } else {
            $unlinkedPayments[] = $pay;
        }
    }

    $baseList = array_merge($parents, $unlinkedPayments);
    usort($baseList, function($a, $b) {
        return strtotime($a['date']) - strtotime($b['date']);
    });

    $finalLedger = [];
    foreach ($baseList as $item) {
        $finalLedger[] = $item;
        $isPayment = (stripos($item['entry_type'] ?? '', 'Payment') !== false);
        if (!$isPayment) {
            $parentKey = ($pType === 'client') ? 'invoice_' . $item['id'] : 'po_' . $item['id'];
            if (isset($groupedPayments[$parentKey])) {
                $linked = $groupedPayments[$parentKey];
                usort($linked, function($a, $b) {
                    return strtotime($a['date']) - strtotime($b['date']);
                });
                foreach ($linked as $pay) {
                    $finalLedger[] = $pay;
                }
            }
        }
    }
    $ledger = $finalLedger;

    // Totals calculation
    $totalDebit = $totalCredit = 0;
    $totalBase = 0;
    $totalTax = 0;
    foreach ($ledger as $r) { 
        $isPayment = stripos($r['entry_type'] ?? '', 'Payment') !== false;
        if (!$isPayment) {
            $totalDebit += floatval($r['debit'] ?? 0);
            $totalBase  += floatval($r['base_amt'] ?? 0);
            $totalTax   += floatval($r['tax_amt'] ?? 0);
        } else {
            $totalCredit += floatval($r['credit'] ?? 0);
        }
    }
    $outstanding = $openingBalance + $totalDebit - $totalCredit; // closing balance of the period

    // Build TSV (Plain text)
    $tsvLines = [];
    $tsvLines[] = strtoupper($partnerName) . " — Account Statement";
    $tsvLines[] = ucfirst($pType) . " | Period: " . ($fromDate ? date('d M Y', strtotime($fromDate)) : 'All Time') . " to " . ($toDate ? date('d M Y', strtotime($toDate)) : date('d M Y')) . " | Generated: " . date('d M Y, h:i A');
    $tsvLines[] = "";
    $tsvLines[] = "Total Billed\t" . number_format($totalDebit, 2) . "\t\t\t\t\t\t\t\t\t" . ($pType==='client'?'Total Received':'Total Paid') . "\t" . number_format($totalCredit, 2) . "\t\tClosing Balance\t" . (abs($outstanding) < 0.01 ? "0.00" : number_format(abs($outstanding), 2) . " " . ($outstanding > 0 ? ($pType==='client'?'DUE':'PAYABLE') : 'ADV'));
    $tsvLines[] = "";

    // Columns
    $headers = [
        "SL#",
        ($pType === 'client') ? "Doc / Invoice No" : "PO / Document No",
        "Date",
        "Service",
        ($pType === 'client') ? "Cust PO No" : "Vendor Inv No",
        ($pType === 'client') ? "PO Date" : "Inv Date",
        "Campaign / Brand",
        "Period",
        "Type",
        "Remark",
        "Base Amt (₹)",
        "Tax GST (₹)",
        "Total Billed (₹)",
        ($pType === 'client') ? "Received (₹)" : "Paid Out (₹)",
        "Balance (₹)"
    ];
    $tsvLines[] = implode("\t", $headers);

    // Build Rich HTML Table
    $htmlRows = [];
    $htmlRows[] = '<table border="1" cellpadding="6" cellspacing="0" style="font-family: Arial, sans-serif; font-size: 11px; border-collapse: collapse; width: 100%;">';
    
    // Title row
    $htmlRows[] = '<tr><td colspan="15" style="background: #ffffff; font-size: 16px; font-weight: bold; text-align: center; padding: 10px; border: 1px solid #cbd5e1;">' . strtoupper(htmlspecialchars($partnerName)) . ' — Account Statement</td></tr>';
    $htmlRows[] = '<tr><td colspan="15" style="background: #f8fafc; font-size: 11px; color: #475569; text-align: center; padding: 6px; border: 1px solid #cbd5e1;">' . ucfirst($pType) . ' | Period: ' . ($fromDate ? date('d M Y', strtotime($fromDate)) : 'All Time') . ' to ' . ($toDate ? date('d M Y', strtotime($toDate)) : date('d M Y')) . ' | Generated: ' . date('d M Y, h:i A') . '</td></tr>';
    $htmlRows[] = '<tr><td colspan="15" style="height: 6px; background: #ffffff; border: none;"></td></tr>';

    // Summary header
    $htmlRows[] = '<tr>' .
        '<td colspan="5" style="background: #f1f5f9; font-weight: bold; border: 1px solid #cbd5e1;">Total Billed</td>' .
        '<td colspan="2" style="background: #f1f5f9; font-weight: bold; text-align: right; border: 1px solid #cbd5e1;">' . number_format($totalDebit, 2) . '</td>' .
        '<td colspan="4" style="background: #f1f5f9; font-weight: bold; border: 1px solid #cbd5e1;">' . ($pType === 'client' ? 'Total Received' : 'Total Paid') . '</td>' .
        '<td colspan="2" style="background: #f1f5f9; font-weight: bold; text-align: right; border: 1px solid #cbd5e1; color: #059669;">' . number_format($totalCredit, 2) . '</td>' .
        '<td style="background: #fef9c3; font-weight: bold; border: 1px solid #cbd5e1;">Closing Balance</td>' .
        '<td style="background: #fef9c3; font-weight: bold; text-align: right; border: 1px solid #cbd5e1; color: ' . ($outstanding > 0 ? '#dc2626' : '#059669') . ';">' . (abs($outstanding) < 0.01 ? '0.00' : '₹' . number_format(abs($outstanding), 2) . ' ' . ($outstanding > 0 ? ($pType === 'client' ? 'DUE' : 'PAYABLE') : 'ADV')) . '</td>' .
    '</tr>';
    $htmlRows[] = '<tr><td colspan="15" style="height: 6px; background: #ffffff; border: none;"></td></tr>';

    // Table Header
    $thCells = array_map(function($h) {
        return '<th style="background-color: #17A589; color: #ffffff; font-weight: bold; text-align: center; padding: 8px 6px; border: 1px solid #138d75; white-space: nowrap;">' . htmlspecialchars($h) . '</th>';
    }, $headers);
    $htmlRows[] = '<tr>' . implode('', $thCells) . '</tr>';

    if ($fromDate) {
        $htmlRows[] = '<tr><td colspan="14" style="background: #eef2ff; font-weight: bold; color: #3730a3; border: 1px solid #cbd5e1;">Opening Balance b/f as on ' . date('d M Y', strtotime($fromDate)) . '</td>' .
            '<td style="background: #eef2ff; font-weight: bold; text-align: right; border: 1px solid #cbd5e1; color: ' . ($openingBalance > 0 ? '#dc2626' : '#059669') . ';">' . (abs($openingBalance) < 0.01 ? '₹0.00' : '₹' . number_format(abs($openingBalance), 2) . ' ' . ($openingBalance > 0 ? ($pType === 'client' ? 'DUE' : 'PAYABLE') : 'ADV')) . '</td></tr>';
    }

    $sl = 1;
    $runBalance = $openingBalance;

    foreach ($ledger as $row) {
        $isPayment = (stripos($row['entry_type'] ?? '', 'Payment') !== false);
        
        if (!$isPayment) {
            $runBalance += $row['total_amt'];
        } else {
            $runBalance -= $row['total_amt'];
        }

        if (abs($runBalance) < 0.01) {
            $balStr = '0.00';
            $balColor = '#475569';
        } elseif ($runBalance > 0) {
            $balStr = '₹' . number_format($runBalance, 2) . ' ' . ($pType === 'client' ? 'DUE' : 'PAYABLE');
            $balColor = '#dc2626';
        } else {
            $balStr = '₹' . number_format(abs($runBalance), 2) . ' ADV';
            $balColor = '#059669';
        }

        $docRef = '';
        if ($isPayment) {
            if ($pType === 'client' && !empty($row['invoice_number'])) {
                $docRef = 'pay Against ' . $row['invoice_number'];
            } elseif ($pType === 'vendor' && !empty($row['po_number_linked'])) {
                $docRef = 'pay Against ' . $row['po_number_linked'];
            } elseif ($pType === 'vendor' && !empty($row['po_number'])) {
                $docRef = 'pay Against ' . $row['po_number'];
            } else {
                $docRef = $row['ref'] ?? 'Payment';
            }
        } else {
            $docRef = $row['ref'] ?? 'N/A';
        }

        $periodLines = ledgerPeriodLines($row);
        $periodStr = implode('; ', $periodLines); // one line for the tab-separated copy

        $poDateStr = (!empty($row['po_date']) && $row['po_date'] !== '0000-00-00') ? date('d M Y', strtotime($row['po_date'])) : '';

        $cParts = [];
        if (!empty($row['campaign_name'])) $cParts[] = trim($row['campaign_name']);
        if (!empty($row['brand_name'])) $cParts[] = trim($row['brand_name']);
        $campStr = implode(' / ', $cParts);

        $baseVal = (!$isPayment) ? number_format($row['base_amt'], 2, '.', '') : '—';
        $taxVal  = (!$isPayment && $row['tax_amt'] > 0) ? number_format($row['tax_amt'], 2, '.', '') : '—';
        $totVal  = (!$isPayment) ? number_format($row['total_amt'], 2, '.', '') : '—';
        $recVal  = ($isPayment) ? number_format($row['total_amt'], 2, '.', '') : '—';

        // Add to TSV
        $tsvRow = [
            $sl++,
            $docRef,
            date('d M Y', strtotime($row['date'])),
            $row['service_type'] ?? '',
            $row['po_number'] ?? '',
            $poDateStr,
            $campStr,
            $periodStr,
            $row['entry_type'],
            ledgerRemarkOnly($row['remark'] ?? ''),
            $baseVal,
            $taxVal,
            $totVal,
            $recVal,
            $balStr
        ];
        $tsvLines[] = implode("\t", $tsvRow);

        // Add to HTML
        $bg = $isPayment ? '#f0fdf4' : '#fffdfa';
        $htmlRows[] = '<tr style="background-color: ' . $bg . ';">' .
            '<td style="text-align: center; border: 1px solid #cbd5e1;">' . ($sl - 1) . '</td>' .
            '<td style="border: 1px solid #cbd5e1; font-weight: ' . ($isPayment ? 'normal' : 'bold') . '; color: ' . ($isPayment ? '#059669' : '#0f172a') . ';">' . htmlspecialchars($docRef) . '</td>' .
            '<td style="text-align: center; border: 1px solid #cbd5e1;">' . date('d M Y', strtotime($row['date'])) . '</td>' .
            '<td style="text-align: center; border: 1px solid #cbd5e1;">' . htmlspecialchars($row['service_type'] ?? '') . '</td>' .
            '<td style="border: 1px solid #cbd5e1;">' . htmlspecialchars($row['po_number'] ?? '') . '</td>' .
            '<td style="text-align: center; border: 1px solid #cbd5e1;">' . htmlspecialchars($poDateStr) . '</td>' .
            '<td style="border: 1px solid #cbd5e1;">' . htmlspecialchars($campStr) . '</td>' .
            '<td style="border: 1px solid #cbd5e1;">' . implode('<br>', array_map('htmlspecialchars', $periodLines)) . '</td>' .
            '<td style="text-align: center; border: 1px solid #cbd5e1;">' . htmlspecialchars($row['entry_type']) . '</td>' .
            '<td style="border: 1px solid #cbd5e1;">' . htmlspecialchars(ledgerRemarkOnly($row['remark'] ?? '')) . '</td>' .
            '<td style="text-align: right; border: 1px solid #cbd5e1;">' . ($baseVal !== '—' ? number_format((float)$baseVal, 2) : '—') . '</td>' .
            '<td style="text-align: right; border: 1px solid #cbd5e1;">' . ($taxVal !== '—' ? number_format((float)$taxVal, 2) : '—') . '</td>' .
            '<td style="text-align: right; border: 1px solid #cbd5e1; font-weight: bold;">' . ($totVal !== '—' ? number_format((float)$totVal, 2) : '—') . '</td>' .
            '<td style="text-align: right; border: 1px solid #cbd5e1; font-weight: bold; color: #059669;">' . ($recVal !== '—' ? number_format((float)$recVal, 2) : '—') . '</td>' .
            '<td style="text-align: right; border: 1px solid #cbd5e1; font-weight: bold; color: ' . $balColor . ';">' . $balStr . '</td>' .
        '</tr>';
    }

    // Totals row
    $tsvLines[] = "Closing Balance\t\t\t\t\t\t\t\t\t\t" . number_format($totalBase, 2) . "\t" . number_format($totalTax, 2) . "\t" . number_format($totalDebit, 2) . "\t" . number_format($totalCredit, 2) . "\t" . (abs($outstanding) < 0.01 ? "0.00" : number_format(abs($outstanding), 2) . " " . ($outstanding > 0 ? ($pType==='client'?'DUE':'PAYABLE') : 'ADV'));

    $htmlRows[] = '<tr style="background-color: #FEF9C3; font-weight: bold;">' .
        '<td colspan="10" style="text-align: right; border: 1px solid #AAAAAA; padding: 8px;">Closing Balance</td>' .
        '<td style="text-align: right; border: 1px solid #AAAAAA;">' . number_format($totalBase, 2) . '</td>' .
        '<td style="text-align: right; border: 1px solid #AAAAAA;">' . number_format($totalTax, 2) . '</td>' .
        '<td style="text-align: right; border: 1px solid #AAAAAA;">' . number_format($totalDebit, 2) . '</td>' .
        '<td style="text-align: right; border: 1px solid #AAAAAA; color: #059669;">' . number_format($totalCredit, 2) . '</td>' .
        '<td style="text-align: right; border: 1px solid #AAAAAA; color: ' . ($outstanding > 0 ? '#dc2626' : '#059669') . ';">' . (abs($outstanding) < 0.01 ? '0.00' : '₹' . number_format(abs($outstanding), 2) . ' ' . ($outstanding > 0 ? ($pType==='client'?'DUE':'PAYABLE') : 'ADV')) . '</td>' .
    '</tr>';

    $htmlRows[] = '</table>';

    echo json_encode([
        'success'      => true,
        'partner_name' => $partnerName,
        'tsv'          => implode("\r\n", $tsvLines),
        'html'         => implode("\n", $htmlRows),
        'rows_count'   => count($ledger)
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
