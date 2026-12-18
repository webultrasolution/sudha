<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
include_once __DIR__ . '/../../includes/fy_functions.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$activeEntityId = $_SESSION['active_entity_id'] ?? null;

$partner_id = isset($_GET['partner_id']) ? intval($_GET['partner_id']) : 0;
if (!$partner_id) die("Invalid Partner ID.");

// Allow access if logged in with permission OR if valid secure statement token provided
$token = $_GET['token'] ?? '';
$expectedToken = md5($partner_id . 'sudha_statement_secret_2026');
if ($token !== $expectedToken && !isLoggedIn()) {
    requirePermission('financials', 'view');
}

$stmt = $pdo->prepare("SELECT * FROM partners WHERE id = ?");
$stmt->execute([$partner_id]);
$partner = $stmt->fetch();
if (!$partner) die("Partner not found.");

$pType       = $partner['type'];
$partnerName = $partner['name'];
$fromDate    = $_GET['from_date'] ?? '';
$toDate      = $_GET['to_date']   ?? '';
$campaign    = $_GET['campaign']  ?? '';

$company = resolveCompanyDetails($activeEntityId);

$ledger = [];

if ($pType === 'client') {
    // 1. Fetch Invoices (client invoices approved)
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
    // Vendor Logic: Purchase orders (vendor invoices approved)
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

// 3. Fetch Payments (Receivable/Payable)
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

// Map paid amounts for invoice/PO balancing
$invoicePaidMap = [];
$poPaidMap = [];

foreach ($payments as $pay) {
    if (!empty($pay['invoice_id'])) {
        $invoicePaidMap[$pay['invoice_id']] = ($invoicePaidMap[$pay['invoice_id']] ?? 0) + $pay['base_amt'];
    }
    if (!empty($pay['proposal_id'])) {
        $poPaidMap[$pay['proposal_id']] = ($poPaidMap[$pay['proposal_id']] ?? 0) + $pay['base_amt'];
    }
}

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

// Group payments directly below their parent invoices/POs, keeping the rest chronological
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

// Compute totals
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
$isAdvance = ($outstanding < 0);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($partnerName); ?> - Statement of Accounts</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=JetBrains+Mono:wght@500;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --primary: #0f766e;
            --primary-dark: #115e59;
            --primary-light: #f0fdfa;
            --slate-900: #0f172a;
            --slate-800: #1e293b;
            --slate-700: #334155;
            --slate-600: #475569;
            --slate-500: #64748b;
            --slate-400: #94a3b8;
            --slate-300: #cbd5e1;
            --slate-200: #e2e8f0;
            --slate-100: #f1f5f9;
            --slate-50: #f8fafc;
            --emerald-700: #047857;
            --emerald-600: #059669;
            --emerald-50: #ecfdf5;
            --rose-700: #be123c;
            --rose-600: #e11d48;
            --rose-50: #fff1f2;
            --amber-700: #b45309;
            --amber-600: #d97706;
            --amber-50: #fffbeb;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background-color: #f1f5f9;
            color: var(--slate-800);
            line-height: 1.35;
            font-size: 11px;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }

        .mono {
            font-family: 'JetBrains Mono', monospace;
        }

        /* Top Action Bar for screen view */
        .action-bar {
            background: #ffffff;
            border-bottom: 1px solid var(--slate-200);
            padding: 10px 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.04);
        }

        .action-bar .brand-info {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .action-bar .brand-info h2 {
            font-size: 14px;
            font-weight: 700;
            color: var(--slate-900);
        }

        .action-bar .brand-info span {
            font-size: 11.5px;
            color: var(--slate-600);
            background: var(--slate-100);
            padding: 2px 8px;
            border-radius: 5px;
            font-weight: 600;
        }

        .action-buttons {
            display: flex;
            gap: 8px;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 14px;
            font-size: 11.5px;
            font-weight: 700;
            border-radius: 6px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.15s ease;
            border: 1px solid transparent;
        }

        .btn-primary {
            background: var(--primary);
            color: #ffffff;
            box-shadow: 0 1px 3px rgba(15, 118, 110, 0.25);
        }
        .btn-primary:hover {
            background: var(--primary-dark);
        }

        .btn-excel {
            background: #107c41;
            color: #ffffff;
            box-shadow: 0 1px 3px rgba(16, 124, 65, 0.25);
        }
        .btn-excel:hover {
            background: #0b5c30;
        }

        .btn-secondary {
            background: #ffffff;
            border-color: var(--slate-300);
            color: var(--slate-700);
        }
        .btn-secondary:hover {
            background: var(--slate-50);
            color: var(--slate-900);
        }

        /* Container & Page Layout */
        .page-container {
            max-width: 1360px;
            margin: 15px auto 30px auto;
            background: #ffffff;
            padding: 24px 28px;
            border-radius: 10px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            border: 1px solid var(--slate-200);
        }

        /* Statement Header */
        .statement-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            padding-bottom: 12px;
            border-bottom: 1.5px solid var(--slate-800);
            margin-bottom: 12px;
        }

        .company-col {
            flex: 1.4;
        }

        .company-logo {
            max-height: 52px;
            max-width: 240px;
            object-fit: contain;
            margin-bottom: 6px;
            display: block;
        }

        .company-name {
            font-size: 16px;
            font-weight: 800;
            color: #8B1A1A;
            letter-spacing: -0.2px;
            line-height: 1.2;
            margin-bottom: 4px;
            text-transform: uppercase;
        }

        .company-address {
            font-size: 10px;
            color: var(--slate-600);
            line-height: 1.4;
            margin-bottom: 4px;
            max-width: 520px;
        }

        .company-tax-ids {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            font-size: 9.5px;
            color: var(--slate-700);
            font-weight: 600;
        }

        .company-tax-ids span strong {
            color: var(--slate-900);
        }

        .statement-meta-col {
            flex: 1;
            text-align: right;
            display: flex;
            flex-direction: column;
            align-items: flex-end;
        }

        .statement-badge {
            display: inline-block;
            background: var(--slate-900);
            color: #ffffff;
            font-size: 11.5px;
            font-weight: 800;
            letter-spacing: 0.8px;
            text-transform: uppercase;
            padding: 4px 12px;
            border-radius: 4px;
            margin-bottom: 6px;
        }

        .meta-grid {
            display: grid;
            grid-template-columns: auto auto;
            gap: 2px 10px;
            font-size: 10px;
            text-align: right;
        }

        .meta-grid .lbl {
            color: var(--slate-500);
            font-weight: 600;
        }

        .meta-grid .val {
            color: var(--slate-900);
            font-weight: 700;
        }

        /* 2-Column Info & KPI Cards */
        .info-kpi-row {
            display: grid;
            grid-template-columns: 1.3fr 1fr;
            gap: 14px;
            margin-bottom: 12px;
        }

        .partner-card {
            background: var(--slate-50);
            border: 1px solid var(--slate-200);
            border-radius: 8px;
            padding: 10px 14px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        .card-heading {
            font-size: 9px;
            text-transform: uppercase;
            font-weight: 800;
            color: var(--slate-500);
            letter-spacing: 0.6px;
            margin-bottom: 4px;
            border-bottom: 1px solid var(--slate-200);
            padding-bottom: 3px;
        }

        .partner-title {
            font-size: 12.5px;
            font-weight: 800;
            color: var(--slate-900);
            margin-bottom: 3px;
            text-transform: uppercase;
        }

        .partner-meta {
            font-size: 9.5px;
            color: var(--slate-600);
            line-height: 1.35;
        }

        .partner-tags {
            margin-top: 6px;
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            font-size: 9.5px;
            font-weight: 600;
            color: var(--slate-700);
        }

        .kpi-container {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
        }

        .kpi-box {
            background: #ffffff;
            border: 1px solid var(--slate-200);
            border-radius: 8px;
            padding: 8px 10px;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }

        .kpi-box.billed {
            border-left: 3.5px solid #0284c7;
            background: #f0f9ff;
        }

        .kpi-box.received {
            border-left: 3.5px solid var(--emerald-600);
            background: var(--emerald-50);
        }

        .kpi-box.due {
            border-left: 3.5px solid var(--rose-600);
            background: var(--rose-50);
        }

        .kpi-box.advance {
            border-left: 3.5px solid var(--emerald-600);
            background: var(--emerald-50);
        }

        .kpi-box .kpi-label {
            font-size: 8.5px;
            font-weight: 800;
            text-transform: uppercase;
            color: var(--slate-600);
            letter-spacing: 0.4px;
            margin-bottom: 2px;
        }

        .kpi-box .kpi-val {
            font-size: 13px;
            font-weight: 800;
            color: var(--slate-900);
        }

        .kpi-box.due .kpi-val {
            color: var(--rose-600);
        }

        .kpi-box.advance .kpi-val {
            color: var(--emerald-600);
        }

        .kpi-sub {
            font-size: 8px;
            font-weight: 700;
            margin-top: 2px;
        }

        /* The Standard Ledger Table */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            margin-bottom: 12px;
            border: 1px solid var(--slate-800);
            border-radius: 6px;
        }

        .ledger-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 9.5px;
            text-align: left;
            background: #ffffff;
        }

        .ledger-table thead th {
            background-color: #17A589;
            color: #ffffff;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 8.5px;
            letter-spacing: 0.3px;
            padding: 6px 5px;
            border: 1px solid #138d75;
            vertical-align: middle;
            white-space: nowrap;
        }

        .ledger-table thead th.text-center { text-align: center; }
        .ledger-table thead th.text-right { text-align: right; }

        .ledger-table tbody td {
            padding: 5px 6px;
            border: 1px solid #cbd5e1;
            vertical-align: middle;
            color: var(--slate-800);
            line-height: 1.3;
        }

        .ledger-table tbody tr.row-invoice {
            background-color: #fffdfa;
        }

        .ledger-table tbody tr.row-invoice:hover {
            background-color: #fef3c7;
        }

        .ledger-table tbody tr.row-payment {
            background-color: #f0fdf4;
        }

        .ledger-table tbody tr.row-payment:hover {
            background-color: #dcfce7;
        }

        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .font-bold { font-weight: 700; }
        .font-semibold { font-weight: 600; }

        .tag-service {
            display: inline-block;
            font-size: 8px;
            font-weight: 700;
            padding: 1px 4px;
            border-radius: 3px;
            background: var(--slate-100);
            color: var(--slate-700);
            border: 1px solid var(--slate-200);
        }

        .tag-payment-ref {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 9px;
            font-weight: 700;
            color: var(--emerald-700);
        }

        .badge-type {
            font-size: 8px;
            font-weight: 800;
            text-transform: uppercase;
            padding: 1.5px 4px;
            border-radius: 3px;
            display: inline-block;
        }
        .badge-inv { background: #ffedd5; color: #9a3412; }
        .badge-po { background: #ffedd5; color: #9a3412; }
        .badge-pay { background: #dcfce7; color: #166534; }

        .bal-due {
            color: var(--rose-600);
            font-weight: 700;
        }
        .bal-adv {
            color: var(--emerald-600);
            font-weight: 700;
        }

        /* Totals Footer Row */
        .ledger-table tfoot tr td {
            background-color: #FEF9C3;
            border-top: 1.5px solid var(--slate-800);
            border-bottom: 1.5px solid var(--slate-800);
            padding: 6px 6px;
            font-weight: 800;
            font-size: 10px;
            color: var(--slate-900);
        }

        /* Bottom Section / Details & Signatures */
        .bottom-section {
            display: grid;
            grid-template-columns: 1.35fr 1fr;
            gap: 16px;
            margin-top: 10px;
            break-inside: avoid;
            page-break-inside: avoid;
        }

        .words-and-bank {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .words-box {
            background: var(--slate-50);
            border: 1px solid var(--slate-200);
            border-radius: 6px;
            padding: 6px 10px;
            font-size: 10px;
            line-height: 1.35;
        }

        .words-box strong {
            color: var(--slate-900);
            font-weight: 700;
        }

        .words-text {
            color: var(--slate-800);
            font-style: italic;
            text-transform: capitalize;
            font-weight: 600;
        }

        .bank-details-box {
            background: #ffffff;
            border: 1px dashed var(--slate-300);
            border-radius: 6px;
            padding: 6px 10px;
            font-size: 9.5px;
        }

        .bank-details-box .title {
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            color: var(--primary);
            margin-bottom: 3px;
            letter-spacing: 0.4px;
        }

        .terms-note {
            font-size: 8.5px;
            color: var(--slate-500);
            line-height: 1.3;
            margin-top: 2px;
        }

        .signature-container {
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: flex-end;
            text-align: right;
            border: 1px solid var(--slate-200);
            border-radius: 6px;
            padding: 10px 14px;
            background: var(--slate-50);
            min-height: 100px;
        }

        .sign-for {
            font-size: 9.5px;
            font-weight: 700;
            color: var(--slate-800);
        }

        .sign-img {
            max-height: 42px;
            max-width: 140px;
            object-fit: contain;
            margin: 4px 0;
            display: block;
        }

        .sign-label {
            font-size: 9px;
            font-weight: 700;
            color: var(--slate-600);
            border-top: 1px solid var(--slate-400);
            padding-top: 3px;
            width: 150px;
            text-align: center;
        }

        /* Print Specific Rules */
        @media print {
            @page {
                size: A4 landscape;
                margin: 6mm 8mm 6mm 8mm;
            }

            body {
                background: #ffffff !important;
                padding: 0 !important;
                margin: 0 !important;
                font-size: 9.5px !important;
            }

            .action-bar {
                display: none !important;
            }

            .page-container {
                max-width: 100% !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                border: none !important;
                box-shadow: none !important;
            }

            .table-responsive {
                overflow: visible !important;
                border: 1px solid #000000 !important;
            }

            .ledger-table {
                font-size: 8.5px !important;
            }

            .ledger-table thead th {
                background-color: #17A589 !important;
                color: #ffffff !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                padding: 4px 4px !important;
                font-size: 8px !important;
            }

            .ledger-table tbody td {
                padding: 3.5px 4px !important;
                border: 1px solid #cbd5e1 !important;
                color: #000000 !important;
            }

            .ledger-table tfoot tr td {
                background-color: #FEF9C3 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                padding: 4px 4px !important;
                font-size: 9px !important;
            }

            thead {
                display: table-header-group !important;
            }

            tr {
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .bottom-section {
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }
        }
    </style>
</head>
<body>

<!-- Interactive Action Toolbar -->
<div class="action-bar no-print">
    <div class="brand-info">
        <h2><i class="fas fa-file-invoice-dollar" style="color: var(--primary);"></i> Statement of Accounts</h2>
        <span><?php echo htmlspecialchars($partnerName); ?></span>
        <?php if ($fromDate || $toDate): ?>
            <span style="background: #e0f2fe; color: #0369a1;"><i class="fas fa-calendar-alt"></i> <?php echo $fromDate ? date('d M Y', strtotime($fromDate)) : 'Start'; ?> &rarr; <?php echo $toDate ? date('d M Y', strtotime($toDate)) : date('d M Y'); ?></span>
        <?php endif; ?>
        <?php if ($campaign): ?>
            <span style="background: #fef3c7; color: #92400e;"><i class="fas fa-bullhorn"></i> <?php echo htmlspecialchars($campaign); ?></span>
        <?php endif; ?>
    </div>
    <div class="action-buttons">
        <?php if (isLoggedIn()): // email sending is for CRM users only, not for parties opening a shared link ?>
        <button onclick="sendStatementEmail()" class="btn" style="background: #ea4335; color: #ffffff; box-shadow: 0 1px 3px rgba(234,67,53,0.3);">
            <i class="fas fa-paper-plane"></i> Email (SMTP)
        </button>
        <?php endif; ?>
        <button onclick="sendStatementWhatsApp()" class="btn" style="background: #25D366; color: #ffffff; box-shadow: 0 1px 3px rgba(37,211,102,0.3);">
            <i class="fab fa-whatsapp"></i> WhatsApp Share
        </button>
        <button onclick="openInGSheet()" class="btn" style="background: #0f9d58; color: #ffffff; box-shadow: 0 1px 3px rgba(15, 157, 88, 0.3);">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;">
                <path d="M19 3H5C3.9 3 3 3.9 3 5V19C3 20.1 3.9 21 5 21H19C20.1 21 21 20.1 21 19V5C21 3.9 20.1 3 19 3Z" fill="#ffffff"/>
                <path d="M7 7H17V9H7V7ZM7 11H17V13H7V11ZM7 15H14V17H7V15Z" fill="#0F9D58"/>
            </svg>
            Open in GSheet
        </button>
        <button onclick="window.print()" class="btn btn-primary">
            <i class="fas fa-print"></i> Print / Save PDF
        </button>
        <a href="export_ledger_csv.php?partner_id=<?php echo $partner_id; ?>&token=<?php echo md5($partner_id . 'sudha_statement_secret_2026'); ?><?php echo $fromDate ? '&from_date='.urlencode($fromDate) : ''; ?><?php echo $toDate ? '&to_date='.urlencode($toDate) : ''; ?><?php echo $campaign ? '&campaign='.urlencode($campaign) : ''; ?>" class="btn btn-excel">
            <i class="fas fa-file-excel"></i> Export Excel
        </a>
        <button onclick="window.close()" class="btn btn-secondary">
            <i class="fas fa-times"></i> Close
        </button>
    </div>
</div>

<div class="page-container">

    <!-- Header Section -->
    <div class="statement-header">
        <div class="company-col">
            <?php 
            $logoPath = !empty($company['letterhead']) ? $company['letterhead'] : ($company['logo'] ?? '');
            if (!empty($logoPath) && file_exists(__DIR__ . '/../../assets/images/' . $logoPath)): 
            ?>
                <img src="../../assets/images/<?php echo htmlspecialchars($logoPath); ?>" class="company-logo" alt="<?php echo htmlspecialchars($company['name']); ?>">
            <?php else: ?>
                <div class="company-name"><?php echo htmlspecialchars($company['name']); ?></div>
            <?php endif; ?>

            <div class="company-address">
                <?php echo nl2br(htmlspecialchars($company['address'])); ?>
                <?php if (!empty($company['phone']) || !empty($company['email'])): ?>
                    <br><strong>Phone:</strong> <?php echo htmlspecialchars($company['phone']); ?> &nbsp;|&nbsp; <strong>Email:</strong> <?php echo htmlspecialchars($company['email']); ?>
                <?php endif; ?>
            </div>

            <div class="company-tax-ids">
                <?php if (!empty($company['gstin'])): ?>
                    <span><strong>GSTIN:</strong> <span class="mono"><?php echo htmlspecialchars($company['gstin']); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($company['pan'])): ?>
                    <span><strong>PAN:</strong> <span class="mono"><?php echo htmlspecialchars($company['pan']); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($company['cin'])): ?>
                    <span><strong>CIN:</strong> <span class="mono"><?php echo htmlspecialchars($company['cin']); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($company['msme_number'])): ?>
                    <span><strong>MSME:</strong> <span class="mono"><?php echo htmlspecialchars($company['msme_number']); ?></span></span>
                <?php endif; ?>
            </div>
        </div>

        <div class="statement-meta-col">
            <div class="statement-badge">Statement of Accounts</div>
            <div class="meta-grid">
                <span class="lbl">Statement Period:</span>
                <span class="val">
                    <?php echo $fromDate ? date('d M Y', strtotime($fromDate)) : 'All Historical'; ?> &mdash; <?php echo $toDate ? date('d M Y', strtotime($toDate)) : date('d M Y'); ?>
                </span>

                <span class="lbl">Statement Date:</span>
                <span class="val"><?php echo date('d M Y, h:i A'); ?></span>

                <span class="lbl">Account Type:</span>
                <span class="val" style="text-transform: uppercase;"><?php echo ($pType === 'client') ? 'Client (Debtor)' : 'Vendor (Creditor)'; ?></span>

                <?php if ($campaign): ?>
                    <span class="lbl">Filtered Campaign:</span>
                    <span class="val" style="color: var(--primary);"><?php echo htmlspecialchars($campaign); ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Partner Info & Financial Overview -->
    <div class="info-kpi-row">
        <!-- Partner Information Box -->
        <div class="partner-card">
            <div>
                <div class="card-heading"><?php echo ($pType === 'client') ? 'Billed To / Client Details' : 'Payable To / Vendor Details'; ?></div>
                <div class="partner-title"><?php echo htmlspecialchars($partner['name']); ?></div>
                <div class="partner-meta">
                    <?php echo !empty($partner['address']) ? nl2br(htmlspecialchars($partner['address'])) : 'Address: N/A'; ?><br>
                    <?php if (!empty($partner['contact_person'])): ?>
                        <strong>Attn:</strong> <?php echo htmlspecialchars($partner['contact_person']); ?> &nbsp;|&nbsp; 
                    <?php endif; ?>
                    <strong>Phone:</strong> <?php echo htmlspecialchars($partner['phone'] ?? 'N/A'); ?> &nbsp;|&nbsp; 
                    <strong>Email:</strong> <?php echo htmlspecialchars($partner['email'] ?? 'N/A'); ?>
                </div>
            </div>
            <div class="partner-tags">
                <span><strong>GSTIN:</strong> <span class="mono"><?php echo htmlspecialchars($partner['gstin'] ?: 'Unregistered / N/A'); ?></span></span>
                <?php if (!empty($partner['pan'])): ?>
                    <span><strong>PAN:</strong> <span class="mono"><?php echo htmlspecialchars($partner['pan']); ?></span></span>
                <?php endif; ?>
                <?php if (!empty($partner['state'])): ?>
                    <span><strong>State:</strong> <?php echo htmlspecialchars($partner['state']); ?></span>
                <?php endif; ?>
            </div>
        </div>

        <!-- KPI Financial Summary Cards -->
        <div class="kpi-container">
            <div class="kpi-box billed">
                <div class="kpi-label">Total Invoiced</div>
                <div class="kpi-val mono">₹<?php echo number_format($totalDebit, 2); ?></div>
                <div class="kpi-sub" style="color: #0369a1;">Total Debits</div>
            </div>

            <div class="kpi-box received">
                <div class="kpi-label"><?php echo ($pType === 'client') ? 'Total Received' : 'Total Paid'; ?></div>
                <div class="kpi-val mono">₹<?php echo number_format($totalCredit, 2); ?></div>
                <div class="kpi-sub" style="color: var(--emerald-700);">Total Credits</div>
            </div>

            <div class="kpi-box <?php echo $isAdvance ? 'advance' : ($outstanding > 0 ? 'due' : 'received'); ?>">
                <div class="kpi-label"><?php echo $isAdvance ? 'Advance Balance' : 'Closing Balance'; ?></div>
                <div class="kpi-val mono">₹<?php echo number_format(abs($outstanding), 2); ?></div>
                <div class="kpi-sub <?php echo $isAdvance ? 'bal-adv' : 'bal-due'; ?>">
                    <?php echo $isAdvance ? '● EXCESS / ADVANCE' : ($outstanding > 0 ? '● DUE / OUTSTANDING' : '● SETTLED / NIL'); ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Standard Ledger Table -->
    <div class="table-responsive">
        <table class="ledger-table">
            <thead>
                <tr>
                    <th class="text-center" style="width: 28px;">#</th>
                    <th style="width: 115px;"><?php echo ($pType === 'client') ? 'Doc / Invoice No' : 'PO / Document No'; ?></th>
                    <th class="text-center" style="width: 72px;">Date</th>
                    <th class="text-center" style="width: 65px;">Service</th>
                    <th style="width: 105px;"><?php echo ($pType === 'client') ? 'Cust PO No' : 'Vendor Inv No'; ?></th>
                    <th class="text-center" style="width: 68px;"><?php echo ($pType === 'client') ? 'PO Date' : 'Inv Date'; ?></th>
                    <th style="width: 130px;">Campaign / Brand</th>
                    <th style="width: 120px;">Period</th>
                    <th class="text-center" style="width: 70px;">Type</th>
                    <th>Remark</th>
                    <th class="text-right" style="width: 80px;">Base Amt (₹)</th>
                    <th class="text-right" style="width: 70px;">Tax GST (₹)</th>
                    <th class="text-right" style="width: 90px;">Total Billed (₹)</th>
                    <th class="text-right" style="width: 90px;"><?php echo ($pType === 'client') ? 'Received (₹)' : 'Paid Out (₹)'; ?></th>
                    <th class="text-right" style="width: 100px;">Balance (₹)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($fromDate): ?>
                <tr style="background: #eef2ff;">
                    <td colspan="14" style="font-weight: bold; color: #3730a3;">Opening Balance b/f as on <?php echo date('d M Y', strtotime($fromDate)); ?></td>
                    <td class="text-right" style="font-weight: bold; color: <?php echo $openingBalance > 0 ? '#dc2626' : '#059669'; ?>;"><?php echo (abs($openingBalance) < 0.01 ? '₹0.00' : '₹' . number_format(abs($openingBalance), 2) . ' ' . ($openingBalance > 0 ? ($pType === 'client' ? 'DUE' : 'PAYABLE') : 'ADV')); ?></td>
                </tr>
                <?php endif; ?>
                <?php
                $sl = 1;
                $runBalance = $openingBalance;
                if (empty($ledger)):
                ?>
                <tr>
                    <td colspan="15" class="text-center" style="padding: 20px; color: var(--slate-500); font-style: italic;">
                        No transactions found for the selected criteria.
                    </td>
                </tr>
                <?php 
                else:
                    foreach ($ledger as $row):
                        $isPayment = (stripos($row['entry_type'] ?? '', 'Payment') !== false);
                        
                        $paid = 0;
                        $isInvoiceOrPo = stripos($row['entry_type'] ?? '', 'Invoice') !== false || stripos($row['entry_type'] ?? '', 'PO') !== false || ($row['entry_type'] ?? '') === 'Vendor Invoice';
                        if ($isInvoiceOrPo) {
                            $isPO = ($pType === 'vendor');
                            $paid = $isPO ? ($poPaidMap[$row['id']] ?? 0) : ($invoicePaidMap[$row['id']] ?? 0);
                        }
                        
                        if (!$isPayment) {
                            $runBalance += $row['total_amt'];
                        } else {
                            $runBalance -= $row['total_amt'];
                        }
                        
                        if (abs($runBalance) < 0.01) {
                            $balDisplay = '₹0.00';
                            $balClass = 'color: #64748b; font-weight: 600;';
                        } elseif ($runBalance > 0) {
                            $balDisplay = '₹' . number_format($runBalance, 2) . ' <small style="font-size: 8px; font-weight: 800;">' . ($pType === 'client' ? 'DUE' : 'PAYABLE') . '</small>';
                            $balClass = 'bal-due';
                        } else {
                            $balDisplay = '₹' . number_format(abs($runBalance), 2) . ' <small style="font-size: 8px; font-weight: 800;">ADV</small>';
                            $balClass = 'bal-adv';
                        }
                        $rowClass = $isPayment ? 'row-payment' : 'row-invoice';
                ?>
                <tr class="<?php echo $rowClass; ?>">
                    <td class="text-center font-semibold" style="color: var(--slate-500);"><?php echo $sl++; ?></td>
                    
                    <td class="font-bold">
                        <?php if ($isPayment): ?>
                            <span class="tag-payment-ref">
                                <i class="fas fa-level-up-alt fa-rotate-90"></i>
                                <?php 
                                if ($pType === 'client' && !empty($row['invoice_number'])) {
                                    echo 'pay Against ' . htmlspecialchars($row['invoice_number']);
                                } elseif ($pType === 'vendor' && !empty($row['po_number_linked'])) {
                                    echo 'pay Against ' . htmlspecialchars($row['po_number_linked']);
                                } elseif ($pType === 'vendor' && !empty($row['po_number'])) {
                                    echo 'pay Against ' . htmlspecialchars($row['po_number']);
                                } else {
                                    echo htmlspecialchars($row['ref'] ?? 'Payment');
                                }
                                ?>
                            </span>
                        <?php else: ?>
                            <span style="color: var(--slate-900);"><?php echo htmlspecialchars($row['ref'] ?? 'N/A'); ?></span>
                        <?php endif; ?>
                    </td>

                    <td class="text-center font-semibold mono" style="font-size: 9.5px;"><?php echo date('d M Y', strtotime($row['date'])); ?></td>

                    <td class="text-center">
                        <?php if (!empty($row['service_type'])): ?>
                            <span class="tag-service"><?php echo htmlspecialchars($row['service_type']); ?></span>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>

                    <td class="font-semibold" style="font-size: 9.5px;"><?php echo htmlspecialchars($row['po_number'] ?? '—'); ?></td>

                    <td class="text-center mono" style="font-size: 9px; color: var(--slate-600);">
                        <?php echo (!empty($row['po_date']) && $row['po_date'] !== '0000-00-00') ? date('d M Y', strtotime($row['po_date'])) : '—'; ?>
                    </td>

                    <td style="font-size: 9.5px;">
                        <?php 
                        $cParts = [];
                        if (!empty($row['campaign_name'])) $cParts[] = trim($row['campaign_name']);
                        if (!empty($row['brand_name'])) $cParts[] = trim($row['brand_name']);
                        echo htmlspecialchars(!empty($cParts) ? implode(' / ', $cParts) : '—');
                        ?>
                    </td>

                    <td style="font-size: 9px; color: var(--slate-600);">
                        <?php 
                        $periodLines = ledgerPeriodLines($row);
                        echo $periodLines ? implode('<br>', array_map('htmlspecialchars', $periodLines)) : '—';
                        ?>
                    </td>

                    <td class="text-center">
                        <?php if ($isPayment): ?>
                            <span class="badge-type badge-pay">Payment</span>
                        <?php elseif ($pType === 'vendor'): ?>
                            <span class="badge-type badge-po"><?php echo htmlspecialchars($row['entry_type']); ?></span>
                        <?php else: ?>
                            <span class="badge-type badge-inv"><?php echo htmlspecialchars($row['entry_type']); ?></span>
                        <?php endif; ?>
                    </td>

                    <td style="font-size: 9px; color: var(--slate-600);">
                        <?php $rmk = ledgerRemarkOnly($row['remark'] ?? ''); echo $rmk !== '' ? htmlspecialchars($rmk) : '—'; ?>
                    </td>

                    <td class="text-right mono">
                        <?php echo (!$isPayment) ? number_format($row['base_amt'], 2) : '—'; ?>
                    </td>

                    <td class="text-right mono">
                        <?php echo (!$isPayment && $row['tax_amt'] > 0) ? number_format($row['tax_amt'], 2) : '—'; ?>
                    </td>

                    <td class="text-right mono font-bold" style="color: var(--slate-900);">
                        <?php echo (!$isPayment) ? number_format($row['total_amt'], 2) : '—'; ?>
                    </td>

                    <td class="text-right mono font-bold" style="color: var(--emerald-700);">
                        <?php echo ($isPayment) ? number_format($row['total_amt'], 2) : '—'; ?>
                    </td>

                    <td class="text-right mono <?php echo $balClass; ?>" style="<?php echo (abs($runBalance) < 0.01) ? 'color: #64748b;' : ''; ?>">
                        <?php echo $balDisplay; ?>
                    </td>
                </tr>
                <?php 
                    endforeach; 
                endif; 
                ?>
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="10" class="text-right" style="text-transform: uppercase; letter-spacing: 0.4px;">
                        Closing Balance / Statement Totals:
                    </td>
                    <td class="text-right mono">₹<?php echo number_format($totalBase, 2); ?></td>
                    <td class="text-right mono">₹<?php echo number_format($totalTax, 2); ?></td>
                    <td class="text-right mono">₹<?php echo number_format($totalDebit, 2); ?></td>
                    <td class="text-right mono" style="color: var(--emerald-700);">₹<?php echo number_format($totalCredit, 2); ?></td>
                    <td class="text-right mono <?php echo $outstanding > 0 ? 'bal-due' : 'bal-adv'; ?>" style="font-size: 10.5px;">
                        ₹<?php echo number_format(abs($outstanding), 2); ?> <small><?php echo $outstanding > 0 ? ($pType==='client'?'DUE':'PAYABLE') : ($outstanding < 0 ? 'ADV' : 'NIL'); ?></small>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>

    <!-- Bottom Authority & Financial Details -->
    <div class="bottom-section">
        <div class="words-and-bank">
            <div class="words-box">
                <strong>Closing Balance in Words:</strong><br>
                <span class="words-text"><?php echo amountInWords(abs($outstanding)); ?> (<?php echo $outstanding > 0 ? ($pType==='client'?'DUE':'PAYABLE') : ($outstanding < 0 ? 'ADVANCE' : 'NIL'); ?>)</span>
            </div>

            <?php if (!empty($company['bank_details']) && $pType === 'client'): ?>
            <div class="bank-details-box">
                <div class="title"><i class="fas fa-university"></i> Bank Account Details for Remittance</div>
                <div style="white-space: pre-line; color: var(--slate-700); line-height: 1.35; font-family: 'JetBrains Mono', monospace; font-size: 9.5px;">
                    <?php echo htmlspecialchars($company['bank_details']); ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="terms-note">
                <strong>Terms & Notes:</strong>
                <ol style="margin-left: 14px; margin-top: 2px;">
                    <li>Please verify this statement upon receipt. Any discrepancy must be notified in writing within 7 business days.</li>
                    <li>All remittances should be executed in favor of <strong><?php echo htmlspecialchars($company['name']); ?></strong> via RTGS/NEFT/Cheque.</li>
                    <li>This is a computer generated account statement and requires no physical signature under normal transactions.</li>
                </ol>
            </div>
        </div>

        <div class="signature-container">
            <div class="sign-for">
                For <strong><?php echo htmlspecialchars($company['name']); ?></strong>
            </div>

            <div>
                <?php 
                $sigFile = !empty($company['signature']) ? $company['signature'] : '';
                if (!empty($sigFile) && file_exists(__DIR__ . '/../../assets/images/' . $sigFile)): 
                ?>
                    <img src="../../assets/images/<?php echo htmlspecialchars($sigFile); ?>" class="sign-img" alt="Authorized Signature">
                <?php else: ?>
                    <div style="height: 35px;"></div>
                <?php endif; ?>
            </div>

            <div class="sign-label">
                Authorized Signatory
            </div>
        </div>
    </div>

</div>

<script>
async function openInGSheet() {
    Swal.fire({
        title: 'Preparing Google Sheet...',
        text: 'Generating formatted ledger statement...',
        allowOutsideClick: false,
        didOpen: () => {
            Swal.showLoading();
        }
    });

    let url = 'export_ledger_sheet.php?partner_id=<?php echo $partner_id; ?>&token=<?php echo md5($partner_id . 'sudha_statement_secret_2026'); ?><?php echo $fromDate ? '&from_date='.urlencode($fromDate) : ''; ?><?php echo $toDate ? '&to_date='.urlencode($toDate) : ''; ?><?php echo $campaign ? '&campaign='.urlencode($campaign) : ''; ?>';

    try {
        const response = await fetch(url);
        const data = await response.json();
        
        if (!data.success) {
            throw new Error(data.message || 'Failed to fetch ledger data');
        }

        // Copy formatted HTML table & TSV to clipboard
        let copied = false;
        try {
            if (navigator.clipboard && window.ClipboardItem) {
                const blobHtml = new Blob([data.html], { type: 'text/html' });
                const blobText = new Blob([data.tsv], { type: 'text/plain' });
                await navigator.clipboard.write([
                    new ClipboardItem({
                        'text/html': blobHtml,
                        'text/plain': blobText
                    })
                ]);
                copied = true;
            } else if (navigator.clipboard) {
                await navigator.clipboard.writeText(data.tsv);
                copied = true;
            }
        } catch (clipErr) {
            const ta = document.createElement('textarea');
            ta.value = data.tsv;
            document.body.appendChild(ta);
            ta.select();
            document.execCommand('copy');
            document.body.removeChild(ta);
            copied = true;
        }

        // Open Google Sheets in new tab
        const gsheetWin = window.open('https://sheets.new', '_blank');

        Swal.fire({
            icon: 'success',
            title: '<div style="font-size: 1.25rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; justify-content: center; gap: 8px;"><svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M19 3H5C3.9 3 3 3.9 3 5V19C3 20.1 3.9 21 5 21H19C20.1 21 21 20.1 21 19V5C21 3.9 20.1 3 19 3Z" fill="#0F9D58"/><path d="M7 7H17V9H7V7ZM7 11H17V13H7V11ZM7 15H14V17H7V15Z" fill="white"/></svg> Google Sheets Ready!</div>',
            html: `
                <div style="text-align: left; font-size: 0.9rem; color: #334155; line-height: 1.5; padding: 5px 10px;">
                    <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 12px; margin-bottom: 12px; color: #065f46;">
                        <strong style="font-size: 0.95rem; display: block; margin-bottom: 4px;"><i class="fas fa-check-circle"></i> Ledger Statement Copied to Clipboard!</strong>
                        New Google Sheet has opened in a new tab.
                    </div>
                    <div style="font-weight: 700; color: #0f172a; margin-bottom: 6px;">Next Step in Google Sheets:</div>
                    <ol style="margin-left: 20px; color: #475569; font-size: 0.88rem;">
                        <li style="margin-bottom: 4px;">Click inside <strong>Cell A1</strong> in the new Google Sheet tab.</li>
                        <li>Press <kbd style="background: #e2e8f0; border: 1px solid #cbd5e1; padding: 2px 6px; border-radius: 4px; font-weight: 800; color: #0f172a;">Ctrl + V</kbd> (or <kbd style="background: #e2e8f0; border: 1px solid #cbd5e1; padding: 2px 6px; border-radius: 4px; font-weight: 800; color: #0f172a;">Cmd + V</kbd> on Mac).</li>
                    </ol>
                    <div style="font-size: 0.8rem; color: #64748b; margin-top: 10px; font-style: italic;">
                        All colors, borders, titles, and numbers will paste instantly into Google Sheets.
                    </div>
                </div>
            `,
            showConfirmButton: true,
            confirmButtonText: '<i class="fas fa-external-link-alt"></i> Go to Google Sheet',
            confirmButtonColor: '#0f9d58',
            showCancelButton: true,
            cancelButtonText: 'Done',
            cancelButtonColor: '#64748b'
        }).then((result) => {
            if (result.isConfirmed) {
                if (gsheetWin) {
                    gsheetWin.focus();
                } else {
                    window.open('https://sheets.new', '_blank');
                }
            }
        });

    } catch (err) {
        Swal.fire({
            icon: 'error',
            title: 'Error',
            text: err.message
        });
    }
}

// ----------------------------------------------------
// STATEMENT PDF GENERATION & DISPATCH
// ----------------------------------------------------
async function generatePagePdfBlob() {
    try {
        const targetElem = document.querySelector('.page-container') || document.body;
        
        // Hide toolbars temporarily
        const actionBars = document.querySelectorAll('.action-bar, .no-print');
        actionBars.forEach(el => el.style.display = 'none');

        // Show the whole table (not only the part inside its scroll box) so no column is cut on the right
        const scrollBoxes = Array.from(targetElem.querySelectorAll('.table-responsive'));
        const oldBox = scrollBoxes.map(el => el.style.overflow);
        scrollBoxes.forEach(el => el.style.overflow = 'visible');
        const oldW = targetElem.style.width, oldMax = targetElem.style.maxWidth;
        const ledgerTbl = targetElem.querySelector('.ledger-table');
        const needW = Math.ceil(Math.max(targetElem.scrollWidth, ledgerTbl ? ledgerTbl.scrollWidth + 60 : 0));
        if (needW > targetElem.clientWidth) { targetElem.style.maxWidth = 'none'; targetElem.style.width = needW + 'px'; }
        const renderW = Math.ceil(targetElem.getBoundingClientRect().width);

        let canvas;
        try {
            canvas = await html2canvas(targetElem, {
                scale: 2,
                useCORS: true,
                logging: false,
                backgroundColor: '#ffffff',
                width: renderW,
                windowWidth: Math.max(window.innerWidth, renderW + 40)
            });
        } finally {
            // Restore toolbars and layout
            actionBars.forEach(el => el.style.display = '');
            scrollBoxes.forEach((el, i) => el.style.overflow = oldBox[i]);
            targetElem.style.width = oldW; targetElem.style.maxWidth = oldMax;
        }

        const JsPdfConstructor = (window.jspdf && window.jspdf.jsPDF) ? window.jspdf.jsPDF : ((typeof jsPDF !== 'undefined') ? jsPDF : (window.jsPDF || null));
        if (!JsPdfConstructor) {
            console.error('jsPDF not loaded');
            return null;
        }

        const orient = renderW > 1150 ? 'landscape' : 'portrait';
        const pdf = new JsPdfConstructor({
            orientation: orient,
            unit: 'mm',
            format: 'a4',
            compress: true
        });

        const pageWidth = orient === 'landscape' ? 297 : 210;
        const pageHeight = orient === 'landscape' ? 210 : 297;
        const imgWidth = pageWidth;
        const imgHeight = (canvas.height * imgWidth) / canvas.width;
        const imgData = canvas.toDataURL('image/jpeg', 0.95);

        let heightLeft = imgHeight;
        let position = 0;

        pdf.addImage(imgData, 'JPEG', 0, position, imgWidth, imgHeight, undefined, 'FAST');
        heightLeft -= pageHeight;

        while (heightLeft > 5) {
            position = heightLeft - imgHeight;
            pdf.addPage('a4', orient);
            pdf.addImage(imgData, 'JPEG', 0, position, imgWidth, imgHeight, undefined, 'FAST');
            heightLeft -= pageHeight;
        }

        return pdf.output('blob');
    } catch(e) {
        console.error('Error generating PDF:', e);
        return null;
    }
}

async function generatePagePdfBase64() {
    const blob = await generatePagePdfBlob();
    if (!blob) return null;
    return new Promise((resolve) => {
        const reader = new FileReader();
        reader.onloadend = () => {
            const dataUrl = reader.result;
            resolve(dataUrl.split(',')[1] || null);
        };
        reader.onerror = () => resolve(null);
        reader.readAsDataURL(blob);
    });
}

// Send Statement via SMTP Email
async function sendStatementEmail() {
    const partnerId = <?php echo $partner_id; ?>;
    const partnerName = <?php echo json_encode((string)$partner['name'], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const partnerEmail = <?php echo json_encode((string)($partner['email'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const pType = "<?php echo $pType; ?>";
    const totalBilled = <?php echo floatval($totalDebit); ?>;
    const totalReceived = <?php echo floatval($totalCredit); ?>;
    const outstanding = <?php echo floatval($outstanding); ?>;
    const isAdv = (outstanding < 0);

    const fromDate = <?php echo json_encode((string)$fromDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const toDate = <?php echo json_encode((string)$toDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const campaign = <?php echo json_encode((string)$campaign, JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    const defaultSubject = (pType === 'client') 
        ? `Statement of Account: ${partnerName}` 
        : `Vendor Account Statement: ${partnerName}`;

    const defaultMsg = `Dear ${partnerName},\n\nPlease find attached your official Statement of Accounts.\n\nTotal Invoiced: ₹${totalBilled.toLocaleString('en-IN', {minimumFractionDigits: 2})}\nTotal Received: ₹${totalReceived.toLocaleString('en-IN', {minimumFractionDigits: 2})}\n${isAdv ? 'Advance Balance' : 'Outstanding Due'}: ₹${Math.abs(outstanding).toLocaleString('en-IN', {minimumFractionDigits: 2})}\n\nKindly review and let us know if you have any questions.\n\nThank you!`;

    const { value: formValues } = await Swal.fire({
        title: '<div style="display:flex;align-items:center;justify-content:center;gap:0.5rem;color:#ea4335;"><i class="fas fa-paper-plane"></i> Email Statement via SMTP</div>',
        html: `
            <div style="text-align: left; font-size: 0.9rem; margin-top: 0.5rem;">
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px 14px; margin-bottom: 1rem; font-size: 0.85rem;">
                    <strong style="color: #0f172a;">${partnerName}</strong> (${pType.toUpperCase()})<br>
                    <span style="color: #64748b;">Current Balance: </span><strong style="color: ${isAdv ? '#059669' : '#b91c1c'};">₹${Math.abs(outstanding).toLocaleString('en-IN', {minimumFractionDigits: 2})} ${isAdv ? 'ADV' : (pType === 'client' ? 'DUE' : 'PAYABLE')}</strong>
                </div>
                <div style="margin-bottom: 0.85rem;">
                    <label style="font-weight: 700; color: #334155; display: block; margin-bottom: 0.25rem; font-size: 0.82rem;">Recipient Email(s) <span style="color: #ef4444;">*</span></label>
                    <input id="smtp_stmt_email" type="text" value="${partnerEmail}" placeholder="e.g. accounts@client.com, owner@client.com" style="width: 100%; box-sizing: border-box; padding: 0.55rem 0.75rem; border-radius: 6px; border: 1.5px solid #cbd5e1; font-size: 0.9rem;">
                </div>
                <div style="margin-bottom: 0.85rem;">
                    <label style="font-weight: 700; color: #334155; display: block; margin-bottom: 0.25rem; font-size: 0.82rem;">Email Subject</label>
                    <input id="smtp_stmt_subject" type="text" value="${defaultSubject}" style="width: 100%; box-sizing: border-box; padding: 0.55rem 0.75rem; border-radius: 6px; border: 1.5px solid #cbd5e1; font-size: 0.9rem;">
                </div>
                <div style="margin-bottom: 0.5rem;">
                    <label style="font-weight: 700; color: #334155; display: block; margin-bottom: 0.25rem; font-size: 0.82rem;">Message / Remarks</label>
                    <textarea id="smtp_stmt_message" rows="4" style="width: 100%; box-sizing: border-box; padding: 0.55rem 0.75rem; border-radius: 6px; border: 1.5px solid #cbd5e1; font-size: 0.85rem; font-family: inherit;">${defaultMsg}</textarea>
                </div>
                <div style="font-size: 0.75rem; color: #059669; display: flex; align-items: center; gap: 4px; margin-top: 6px;">
                    <i class="fas fa-paperclip"></i> Full Statement PDF will be automatically generated and attached.
                </div>
            </div>
        `,
        focusConfirm: false,
        showCancelButton: true,
        confirmButtonText: '<i class="fas fa-paper-plane"></i> Send Email via SMTP',
        confirmButtonColor: '#ea4335',
        cancelButtonText: '<i class="fab fa-google"></i> Open Gmail Web',
        cancelButtonColor: '#64748b',
        showCloseButton: true,
        preConfirm: () => {
            const emailVal = document.getElementById('smtp_stmt_email').value.trim();
            const subjectVal = document.getElementById('smtp_stmt_subject').value.trim();
            const msgVal = document.getElementById('smtp_stmt_message').value.trim();
            if (!emailVal) {
                Swal.showValidationMessage('Please enter recipient email address.');
                return false;
            }
            return { email: emailVal, subject: subjectVal, message: msgVal };
        }
    });

    if (formValues) {
        Swal.fire({
            title: 'Generating & Sending Statement...',
            html: `
                <div style="padding: 10px 0; text-align: center;">
                    <i class="fas fa-file-pdf fa-spin" style="font-size: 2.2rem; color: #ea4335; margin-bottom: 12px;"></i><br>
                    Rendering statement PDF & dispatching via SMTP to <b>${formValues.email}</b>...
                </div>
            `,
            allowOutsideClick: false,
            showConfirmButton: false,
            didOpen: () => { Swal.showLoading(); }
        });

        try {
            const pdfBase64 = await generatePagePdfBase64();
            const cleanName = partnerName.replace(/[^a-zA-Z0-9_-]/g, '_');
            const pdfFileName = `Statement_${cleanName}.pdf`;

            const formData = new FormData();
            formData.append('partner_id', partnerId);
            formData.append('token', '<?php echo md5($partner_id . "sudha_statement_secret_2026"); ?>');
            formData.append('email', formValues.email);
            formData.append('subject', formValues.subject);
            formData.append('message', formValues.message);
            formData.append('from_date', fromDate);
            formData.append('to_date', toDate);
            formData.append('campaign', campaign);
            formData.append('total_billed', totalBilled);
            formData.append('total_received', totalReceived);
            formData.append('outstanding', outstanding);
            if (pdfBase64) {
                formData.append('ledger_pdf_base64', pdfBase64);
                formData.append('ledger_pdf_name', pdfFileName);
            }

            const resp = await fetch('../../ajax/send_ledger_email.php', {
                method: 'POST',
                body: formData
            });
            const rawText = await resp.text();
            let res;
            try {
                res = JSON.parse(rawText);
            } catch(e) {
                throw new Error(rawText || 'Invalid response from server.');
            }

            if (res.success) {
                Swal.fire({
                    icon: 'success',
                    title: 'Statement Sent Successfully!',
                    html: `<b>${res.message || 'Statement of Account sent successfully!'}</b><br><br><span style="color:#059669;font-size:0.88rem;"><i class="fas fa-paperclip"></i> Official PDF Attached (${pdfFileName})</span>`,
                    confirmButtonColor: '#0d9488'
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'Sending Failed',
                    text: res.message || 'Could not send statement email via SMTP server.'
                });
            }
        } catch (err) {
            Swal.fire('SMTP Error', err.message || 'Network error occurred.', 'error');
        }
    } else if (Swal.getDismissReason() === Swal.DismissReason.cancel) {
        const emailInput = document.getElementById('smtp_stmt_email')?.value.trim() || partnerEmail;
        const subjectInput = document.getElementById('smtp_stmt_subject')?.value.trim() || defaultSubject;
        const msgInput = document.getElementById('smtp_stmt_message')?.value.trim() || defaultMsg;
        const gmailUrl = `https://mail.google.com/mail/?view=cm&fs=1&to=${encodeURIComponent(emailInput)}&su=${encodeURIComponent(subjectInput)}&body=${encodeURIComponent(msgInput)}`;
        window.open(gmailUrl, '_blank');
    }
}

// Send Statement via WhatsApp Share
async function sendStatementWhatsApp() {
    const partnerName = <?php echo json_encode((string)$partner['name'], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const partnerPhone = <?php echo json_encode((string)($partner['phone'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const pType = "<?php echo $pType; ?>";
    const outstanding = <?php echo floatval($outstanding); ?>;
    const isAdv = (outstanding < 0);

    const cleanName = partnerName.replace(/[^a-zA-Z0-9_-]/g, '_');
    const pdfFileName = `Statement_${cleanName}.pdf`;

    await Swal.fire({
        title: '<div style="display:flex;align-items:center;justify-content:center;gap:0.5rem;color:#25D366;"><i class="fab fa-whatsapp"></i> Share Statement via WhatsApp</div>',
        html: `
            <div style="text-align: left; font-size: 0.9rem; margin-top: 0.75rem;">
                <div style="margin-bottom: 1rem;">
                    <label style="font-weight: 700; color: #1e293b; display: block; margin-bottom: 0.35rem; font-size: 0.85rem;">WhatsApp Number</label>
                    <div style="position: relative;">
                        <i class="fab fa-whatsapp" style="position: absolute; left: 0.85rem; top: 50%; transform: translateY(-50%); color: #25D366; font-size: 1.1rem;"></i>
                        <input id="wa_stmt_phone" type="text" value="${partnerPhone}" placeholder="e.g. 9876543210 (or leave blank for chat selection)" style="width: 100%; box-sizing: border-box; font-size: 0.95rem; font-weight: 600; padding: 0.6rem 0.75rem 0.6rem 2.4rem; border-radius: 8px; border: 1.5px solid #cbd5e1; outline: none;">
                    </div>
                </div>
                <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 10px; padding: 12px 14px; margin-bottom: 1.25rem; display: flex; align-items: center; gap: 0.75rem;">
                    <i class="fas fa-file-pdf" style="color: #dc2626; font-size: 1.8rem; flex-shrink: 0;"></i>
                    <div style="flex: 1; overflow: hidden;">
                        <div style="font-weight: 800; color: #0f172a; font-size: 0.9rem; text-overflow: ellipsis; overflow: hidden; white-space: nowrap;">${pdfFileName}</div>
                        <div style="font-size: 0.75rem; color: #15803d; margin-top: 2px;">${partnerName} • Balance: ₹${Math.abs(outstanding).toLocaleString('en-IN', {minimumFractionDigits: 2})} ${isAdv ? 'ADV' : (pType === 'client' ? 'DUE' : 'PAYABLE')} • Ready for WhatsApp</div>
                    </div>
                </div>
                <div style="display: flex; flex-direction: column; gap: 0.65rem;">
                    <button type="button" id="btnShareStmtWaWeb" style="width: 100%; background: linear-gradient(135deg, #25D366 0%, #128C7E 100%); color: white; border: none; padding: 0.75rem 1rem; border-radius: 8px; font-weight: 800; font-size: 0.92rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 0.5rem; box-shadow: 0 4px 10px rgba(37,211,102,0.35); transition: all 0.2s;" onmouseover="this.style.transform='translateY(-1px)'" onmouseout="this.style.transform='none'">
                        <i class="fab fa-whatsapp" style="font-size: 1.2rem;"></i> Open & Share in WhatsApp Web
                    </button>
                    <div style="display: flex; gap: 0.5rem;">
                        <button type="button" id="btnShareStmtWaApp" style="flex: 1; background: #0284c7; color: white; border: none; padding: 0.65rem 0.75rem; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 0.4rem;">
                            <i class="fas fa-share-alt"></i> WhatsApp App / Mobile
                        </button>
                        <button type="button" id="btnDownloadStmtPdf" style="flex: 1; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; padding: 0.65rem 0.75rem; border-radius: 8px; font-weight: 700; font-size: 0.82rem; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 0.4rem;">
                            <i class="fas fa-download"></i> Download PDF Only
                        </button>
                    </div>
                </div>
            </div>
        `,
        showConfirmButton: false,
        showCancelButton: true,
        cancelButtonText: '<i class="fas fa-times"></i> Close',
        cancelButtonColor: '#94a3b8',
        showCloseButton: true,
        didOpen: () => {
            document.getElementById('btnShareStmtWaWeb')?.addEventListener('click', () => {
                executeStmtShare('web');
            });
            document.getElementById('btnShareStmtWaApp')?.addEventListener('click', () => {
                executeStmtShare('app');
            });
            document.getElementById('btnDownloadStmtPdf')?.addEventListener('click', () => {
                executeStmtShare('download');
            });
        }
    });

    async function executeStmtShare(mode) {
        const phoneInput = document.getElementById('wa_stmt_phone')?.value.trim().replace(/[^0-9]/g, '') || '';
        let phoneFormatted = phoneInput;
        if (phoneFormatted && phoneFormatted.length === 10) phoneFormatted = '91' + phoneFormatted;

        if (mode === 'download') {
            Swal.fire({
                title: 'Generating PDF...',
                text: 'Please wait...',
                allowOutsideClick: false,
                showConfirmButton: false,
                didOpen: () => { Swal.showLoading(); }
            });
            const pdfBlob = await generatePagePdfBlob();
            if (pdfBlob) {
                const blobUrl = URL.createObjectURL(pdfBlob);
                const a = document.createElement('a');
                a.href = blobUrl;
                a.download = pdfFileName;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(blobUrl);
                Swal.fire({
                    icon: 'success',
                    title: 'Statement PDF Downloaded!',
                    text: `${pdfFileName} has been saved to your downloads.`,
                    confirmButtonColor: '#0d9488'
                });
            } else {
                Swal.fire('Error', 'Failed to generate PDF.', 'error');
            }
            return;
        }

        Swal.fire({
            title: 'Preparing Statement PDF...',
            html: `
                <div style="padding: 10px 0; text-align: center;">
                    <i class="fas fa-file-pdf fa-spin" style="font-size: 2.2rem; color: #25D366; margin-bottom: 12px;"></i><br>
                    Rendering official <b>${pdfFileName}</b> for WhatsApp...
                </div>
            `,
            allowOutsideClick: false,
            showConfirmButton: false,
            didOpen: () => { Swal.showLoading(); }
        });

        try {
            const pdfBlob = await generatePagePdfBlob();
            if (!pdfBlob) throw new Error('Could not generate Statement PDF document.');

            const pdfFile = new File([pdfBlob], pdfFileName, { type: 'application/pdf' });

            if (mode === 'app') {
                if (navigator.canShare && navigator.canShare({ files: [pdfFile] })) {
                    Swal.close();
                    try {
                        await navigator.share({
                            files: [pdfFile]
                        });
                    } catch(shareErr) {
                        if (shareErr.name !== 'AbortError') {
                            triggerDesktopStmtWhatsAppShare(pdfBlob, pdfFileName, phoneFormatted, 'app');
                        }
                    }
                } else {
                    triggerDesktopStmtWhatsAppShare(pdfBlob, pdfFileName, phoneFormatted, 'app');
                }
            } else {
                // WhatsApp Web mode
                triggerDesktopStmtWhatsAppShare(pdfBlob, pdfFileName, phoneFormatted, 'web');
            }
        } catch(err) {
            Swal.fire('Error', err.message || 'Failed to prepare Statement PDF for WhatsApp.', 'error');
        }
    }
}

function triggerDesktopStmtWhatsAppShare(pdfBlob, pdfFileName, phoneFormatted, target = 'web') {
    const blobUrl = URL.createObjectURL(pdfBlob);
    const a = document.createElement('a');
    a.href = blobUrl;
    a.download = pdfFileName;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(blobUrl);

    const partnerName = <?php echo json_encode((string)$partner['name'], JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const pType = "<?php echo $pType; ?>";
    const totalBilled = <?php echo floatval($totalDebit); ?>;
    const totalReceived = <?php echo floatval($totalCredit); ?>;
    const outstanding = <?php echo floatval($outstanding); ?>;
    const isAdv = (outstanding < 0);
    const fromDate = <?php echo json_encode((string)$fromDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const toDate = <?php echo json_encode((string)$toDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const campaign = <?php echo json_encode((string)$campaign, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const stmtToken = '<?php echo md5($partner_id . "sudha_statement_secret_2026"); ?>';
    const periodText = (fromDate ? fromDate : 'All Historical') + ' to ' + (toDate ? toDate : '<?php echo date("d M Y"); ?>');

    const balLabel = isAdv ? 'Advance Balance' : (pType === 'client' ? 'Outstanding Due' : 'Outstanding Payable');
    const balStatus = isAdv ? 'ADVANCE' : (pType === 'client' ? 'DUE' : 'PAYABLE');

    const stmtOnlineUrl = `https://sudhacreative.com/modules/financials/export_ledger_pdf.php?partner_id=<?php echo $partner_id; ?>&token=${stmtToken}${fromDate ? '&from_date='+encodeURIComponent(fromDate) : ''}${toDate ? '&to_date='+encodeURIComponent(toDate) : ''}${campaign ? '&campaign='+encodeURIComponent(campaign) : ''}`;

    const waText = `📋 *STATEMENT OF ACCOUNTS*
━━━━━━━━━━━━━━━━━━━━━━━━
Dear *${partnerName}*,

Please find the official Statement of Accounts from *<?php echo addslashes($company['name']); ?>*.

📊 *Account Summary:*
• Period: *${periodText}*
• Total ${pType === 'client' ? 'Invoiced' : 'Billed'}: *₹${totalBilled.toLocaleString('en-IN', {minimumFractionDigits: 2})}*
• Total ${pType === 'client' ? 'Received' : 'Paid'}: *₹${totalReceived.toLocaleString('en-IN', {minimumFractionDigits: 2})}*
• ${balLabel}: *₹${Math.abs(outstanding).toLocaleString('en-IN', {minimumFractionDigits: 2})}* (*${balStatus}*)

📄 *Online Statement PDF & View:*
${stmtOnlineUrl}

*(Note: The Statement PDF has also been downloaded to your computer and can be attached here directly)*

Regards,
*Accounts Dept - <?php echo addslashes($company['name']); ?>*`;

    let waUrl = '';
    if (target === 'app') {
        waUrl = phoneFormatted 
            ? `whatsapp://send?phone=${phoneFormatted}&text=${encodeURIComponent(waText)}` 
            : `whatsapp://send?text=${encodeURIComponent(waText)}`;
    } else {
        waUrl = phoneFormatted 
            ? `https://api.whatsapp.com/send?phone=${phoneFormatted}&text=${encodeURIComponent(waText)}`
            : `https://api.whatsapp.com/send?text=${encodeURIComponent(waText)}`;
    }
    window.open(waUrl, '_blank');

    Swal.fire({
        icon: 'success',
        title: 'PDF Downloaded & WhatsApp Web Opened!',
        html: `
            <div style="text-align: left; font-size: 0.9rem; line-height: 1.5;">
                <p style="margin: 0 0 8px 0;">📄 <b>${pdfFileName}</b> has been downloaded to your computer.</p>
                <p style="margin: 0 0 8px 0;">💬 <b>${target === 'app' ? 'WhatsApp App' : 'WhatsApp Web'}</b> has been opened in a new window/tab.</p>
                <div style="color: #065f46; font-weight: 600; background: #ecfdf5; padding: 10px 14px; border-radius: 8px; border: 1px solid #a7f3d0; margin-top: 10px;">
                    👉 Simply drag & drop the downloaded Statement PDF into WhatsApp chat or click 📎 to attach and send!
                </div>
            </div>
        `,
        confirmButtonText: 'Got It!',
        confirmButtonColor: '#25D366'
    });
}
</script>

<!-- Include html2canvas & jsPDF for PDF generation -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>

</body>
</html>
