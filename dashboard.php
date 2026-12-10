<?php
$activePage = 'dashboard';
$pageTitle = 'Business Intelligence Dashboard';
include_once __DIR__ . '/includes/header.php';
include_once __DIR__ . '/includes/outstanding_functions.php';

/**
 * Ledger statements for every vendor that has bills or payments (cached per request).
 * Each row: id, name, billed, received, net_outstanding.
 */
function dashboardVendorStatements($pdo, $entityId, $pType = 'vendor') {
    static $cache = [];
    $key = $pType . ':' . (string)$entityId;
    if (isset($cache[$key])) return $cache[$key];
    $vendors = $pdo->query($pType === 'client' ? "
        SELECT p.id, p.name FROM partners p
        WHERE p.type = 'client' AND (
            EXISTS (SELECT 1 FROM bookings b JOIN invoices i ON i.booking_id = b.id WHERE b.client_id = p.id AND i.approval_status = 'approved')
            OR EXISTS (SELECT 1 FROM client_printing_rates r WHERE r.client_id = p.id AND r.is_final_invoice = 1)
            OR EXISTS (SELECT 1 FROM client_mounting_rates m WHERE m.client_id = p.id AND m.is_final_invoice = 1)
            OR EXISTS (SELECT 1 FROM payments pay WHERE pay.partner_id = p.id AND pay.type = 'receivable'))
    " : "
        SELECT p.id, p.name FROM partners p
        WHERE p.type = 'vendor' AND (
            EXISTS (SELECT 1 FROM purchase_orders po WHERE po.vendor_id = p.id AND po.approval_status = 'approved')
            OR EXISTS (SELECT 1 FROM vendor_printing_rates r WHERE r.vendor_id = p.id)
            OR EXISTS (SELECT 1 FROM payments pay WHERE pay.partner_id = p.id AND pay.type = 'payable'))
    ")->fetchAll(PDO::FETCH_ASSOC);
    $rows = [];
    foreach ($vendors as $v) {
        $st = getOutstandingStatement($pdo, (int)$v['id'], $pType, $entityId ?: null, 0);
        $rows[] = ['id' => (int)$v['id'], 'name' => $v['name'], 'billed' => (float)$st['billed'],
                   'received' => (float)$st['received'], 'net_outstanding' => (float)$st['net_outstanding']];
    }
    return $cache[$key] = $rows;
}

// Check Dashboard Specific Permission
if (!canView('dashboard')) {
    echo "<div class='card' style='padding: 4rem 2rem; text-align: center; border-radius: 16px; margin: 3rem auto; max-width: 600px; box-shadow: 0 10px 30px rgba(0,0,0,0.05); border: none; background: white;'>
        <div style='background: #fee2e2; color: #ef4444; width: 80px; height: 80px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 2.5rem; margin: 0 auto 2rem;'>
            <i class='fas fa-lock'></i>
        </div>
        <h2 style='color: #0f172a; font-weight: 800; font-size: 1.75rem; margin: 0 0 0.5rem 0;'>Dashboard Locked</h2>
        <p style='color: #64748b; line-height: 1.6; margin: 0 0 2rem 0; font-size: 0.95rem;'>Your current user role does not have authorization to view the Business Intelligence Dashboard. Please use the sidebar to navigate to your assigned modules.</p>
        <div style='display: flex; justify-content: center; gap: 1rem;'>
            <a href='modules/inventory/sites.php' class='btn btn-secondary' style='font-weight: 700; border-radius: 8px; padding: 0.6rem 1.25rem; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;'><i class='fas fa-map-marked-alt'></i> View Sites</a>
            <a href='modules/proposals/proposals.php' class='btn btn-primary' style='font-weight: 700; border-radius: 8px; padding: 0.6rem 1.25rem; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;'><i class='fas fa-file-contract'></i> Proposals</a>
        </div>
    </div>";
    include_once __DIR__ . '/includes/footer.php';
    exit;
}

$canViewFinancials = canView('financials');
$canViewInventory = canView('inventory');
$canViewProposals = canView('proposals');
$canViewBookings = canView('bookings');

$revenue = 0;
$cost = 0;
$profit = 0;
$margin = 0;
$chartLabels = '[]';
$chartRevenue = '[]';
$chartProfit = '[]';

if ($canViewFinancials) {
    // Financial year select logic
    $selectedFY = $_GET['set_fy'] ?? getFinancialYear();
    list($selectedStartPart, $selectedEndPart) = explode('-', $selectedFY);
    $selectedStartYear = 2000 + intval($selectedStartPart);
    $selectedEndYear = 2000 + intval($selectedEndPart);

    $fyStartDateStr = "$selectedStartYear-04-01";
    $fyEndDateStr = "$selectedEndYear-03-31";

    // Financial Data
    $activeEntityId = $_SESSION['active_entity_id'] ?? null;
    $entityCondInv = $activeEntityId ? " AND i.entity_id = $activeEntityId" : "";
    $finStats = $pdo->query("
        SELECT 
            SUM(bi.amount) as revenue,
            SUM(bi.purchase_amount + bi.printing_amount) as cost,
            SUM(bi.amount - (bi.purchase_amount + bi.printing_amount)) as profit
        FROM invoices i
        JOIN booking_items bi ON i.booking_id = bi.booking_id
        WHERE i.type = 'tax' AND i.approval_status = 'approved' $entityCondInv 
          AND COALESCE(i.invoice_date, DATE(i.created_at)) >= '$fyStartDateStr' 
          AND COALESCE(i.invoice_date, DATE(i.created_at)) <= '$fyEndDateStr'
    ")->fetch();

    $revenue = $finStats['revenue'] ?: 0;
    $cost = $finStats['cost'] ?: 0;
    $profit = $finStats['profit'] ?: 0;
    $margin = $revenue > 0 ? ($profit / $revenue) * 100 : 0;

    // Monthly Data for Chart
    $monthlyData = $pdo->query("
        SELECT DATE_FORMAT(COALESCE(i.invoice_date, i.created_at), '%b %Y') as month, 
               SUM(bi.amount) as rev, 
               SUM(bi.amount - (bi.purchase_amount + bi.printing_amount)) as prof
        FROM invoices i
        JOIN booking_items bi ON i.booking_id = bi.booking_id
        WHERE i.type = 'tax' AND i.approval_status = 'approved' $entityCondInv 
          AND COALESCE(i.invoice_date, DATE(i.created_at)) >= '$fyStartDateStr' 
          AND COALESCE(i.invoice_date, DATE(i.created_at)) <= '$fyEndDateStr'
        GROUP BY month 
        ORDER BY MIN(COALESCE(i.invoice_date, i.created_at)) ASC 
        LIMIT 6
    ")->fetchAll();

    $chartLabels = json_encode(array_column($monthlyData, 'month'));
    $chartRevenue = json_encode(array_column($monthlyData, 'rev'));
    $chartProfit = json_encode(array_column($monthlyData, 'prof'));
}

$totalSites = 1;
$bookedSites = 0;
if ($canViewInventory) {
    $totalSites = $pdo->query("SELECT COUNT(*) FROM sites")->fetchColumn() ?: 1;
    // Occupied = site is in an approved, non-cancelled booking whose period covers today (sites.status is never updated)
    $bookedSites = (int)$pdo->query("
        SELECT COUNT(DISTINCT bi.site_id)
        FROM booking_items bi
        JOIN bookings b ON b.id = bi.booking_id
        JOIN sites s ON s.id = bi.site_id
        WHERE b.approval_status = 'approved' AND b.status <> 'cancelled'
          AND CURDATE() BETWEEN COALESCE(bi.start_date, b.start_date) AND COALESCE(bi.end_date, b.end_date)
    ")->fetchColumn();
}

// New Dashboard Metrics & Stats calculations
$pendingCount = 0;
$pendingFeed = [];
if (hasRole('admin')) {
    $activeEntityId = $_SESSION['active_entity_id'] ?? null;
    $entityCondProp = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondPO   = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondBook = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondInv  = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondPay  = $activeEntityId ? " AND entity_id = $activeEntityId" : "";

    $entityCondPropAlias = $activeEntityId ? " AND p.entity_id = $activeEntityId" : "";
    $entityCondPOAlias   = $activeEntityId ? " AND po.entity_id = $activeEntityId" : "";
    $entityCondBookAlias = $activeEntityId ? " AND b.entity_id = $activeEntityId" : "";
    $entityCondInvAlias  = $activeEntityId ? " AND i.entity_id = $activeEntityId" : "";
    $entityCondPayAlias  = $activeEntityId ? " AND pay.entity_id = $activeEntityId" : "";

    $pendingProposals = $pdo->query("SELECT COUNT(*) FROM proposals WHERE approval_status = 'pending_approval' $entityCondProp")->fetchColumn();
    $pendingPOs       = $pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE approval_status = 'pending_approval' $entityCondPO")->fetchColumn();
    $pendingVendorInvoices = $pdo->query("SELECT COUNT(*) FROM purchase_orders WHERE vendor_invoice_approval_status = 'pending' $entityCondPO")->fetchColumn();
    $pendingBookings  = $pdo->query("SELECT COUNT(*) FROM bookings WHERE approval_status = 'pending_approval' $entityCondBook")->fetchColumn();
    $pendingInvoices  = $pdo->query("SELECT COUNT(*) FROM invoices WHERE approval_status = 'pending_approval' $entityCondInv")->fetchColumn();
    $pendingClientPrintings = $pdo->query("SELECT COUNT(DISTINCT po_number) FROM client_printing_rates WHERE approval_status = 'pending_approval'")->fetchColumn();
    $pendingClientMountings = $pdo->query("SELECT COUNT(DISTINCT po_number) FROM client_mounting_rates WHERE approval_status = 'pending_approval'")->fetchColumn();
    $pendingPayments  = $pdo->query("SELECT COUNT(*) FROM payments WHERE approval_status = 'pending_approval' $entityCondPay")->fetchColumn();
    $pendingFlexMounting = 0;
    try { $pendingFlexMounting = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM mounting_trips WHERE approval_status = 'pending_approval') + (SELECT COUNT(DISTINCT COALESCE(payment_number, id)) FROM mounting_payments WHERE kind = 'payment' AND status = 'active' AND approval_status = 'pending_approval')")->fetchColumn(); } catch (Exception $e) {}
    $pendingCount     = $pendingProposals + $pendingPOs + $pendingVendorInvoices + $pendingBookings + $pendingInvoices + $pendingClientPrintings + $pendingClientMountings + $pendingPayments + $pendingFlexMounting;

    $pendingFeed = $pdo->query("
        SELECT CONVERT('Proposal' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(p.proposal_number USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, p.created_at, p.total_amount as amount, CONVERT('proposals' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM proposals p LEFT JOIN entities e ON p.entity_id = e.id WHERE p.approval_status = 'pending_approval' $entityCondPropAlias
        UNION ALL
        SELECT CONVERT('PO' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(po.po_number USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, po.po_date as created_at, po.total_amount as amount, CONVERT('pos' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM purchase_orders po LEFT JOIN entities e ON po.entity_id = e.id WHERE po.approval_status = 'pending_approval' $entityCondPOAlias
        UNION ALL
        SELECT CONVERT('Vendor Invoice' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(po.po_number USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, po.created_at, COALESCE(po.vendor_invoice_amount, po.total_amount) as amount, CONVERT('pos' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM purchase_orders po LEFT JOIN entities e ON po.entity_id = e.id WHERE po.vendor_invoice_approval_status = 'pending' $entityCondPOAlias
        UNION ALL
        SELECT CONVERT('Booking' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(COALESCE(b.booking_number, CONCAT('BK-', b.id)) USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, b.created_at, 0 as amount, CONVERT('bookings' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM bookings b LEFT JOIN entities e ON b.entity_id = e.id WHERE b.approval_status = 'pending_approval' $entityCondBookAlias
        UNION ALL
        SELECT CONVERT('Invoice' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(i.invoice_number USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, i.created_at, i.total_amount as amount, CONVERT('invoices' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM invoices i LEFT JOIN entities e ON i.entity_id = e.id WHERE i.approval_status = 'pending_approval' $entityCondInvAlias
        UNION ALL
        SELECT CONVERT('Payment' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(COALESCE(pay.transaction_id, CONCAT('ID: ', pay.id)) USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, pay.created_at, pay.amount, CONVERT('payments' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM payments pay LEFT JOIN entities e ON pay.entity_id = e.id WHERE pay.approval_status = 'pending_approval' $entityCondPayAlias
        UNION ALL
        SELECT CONVERT('Flex Mounting' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(mt.trip_number USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, mt.created_at, mt.total_amount as amount, CONVERT('flex_mounting' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(e.name USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM mounting_trips mt LEFT JOIN entities e ON mt.entity_id = e.id WHERE mt.approval_status = 'pending_approval'
        UNION ALL
        SELECT CONVERT('Mounting Payment' USING utf8mb4) COLLATE utf8mb4_general_ci as type, CONVERT(COALESCE(MAX(mp.payment_number), CONCAT('#', MIN(mp.id))) USING utf8mb4) COLLATE utf8mb4_general_ci as ref_no, MIN(mp.created_at) as created_at, SUM(mp.amount) as amount, CONVERT('flex_mounting' USING utf8mb4) COLLATE utf8mb4_general_ci as tab, CONVERT(MAX(e.name) USING utf8mb4) COLLATE utf8mb4_general_ci as entity_name
        FROM mounting_payments mp LEFT JOIN entities e ON mp.entity_id = e.id WHERE mp.kind = 'payment' AND mp.status = 'active' AND mp.approval_status = 'pending_approval'
        GROUP BY COALESCE(mp.payment_number, mp.id)
        ORDER BY created_at ASC
        LIMIT 5
    ")->fetchAll();
}

$monthlyBilling = [];
$monthlyCollection = [];
$clientReceivables = [];
$vendorPayables = [];
$outstandingReceivables = 0;
$outstandingPayables = 0;
$chartMonths = '[]';
$chartBilling = '[]';
$chartCollection = '[]';
$currentMonthBilling = 0;
$currentMonthCollection = 0;
$selectedMonth = 'all';
$billingCardTitle = 'Billing';
$collectionCardTitle = 'Collection';
$monthsList = [];

if ($canViewFinancials) {
    // Period filter logic
    $periodFilter = $_GET['period'] ?? 'this_month';
    $fromDate = $_GET['from_date'] ?? '';
    $toDate = $_GET['to_date'] ?? '';

    // Dynamically calculate available Financial Years
    $currentFY = getFinancialYear();
    list($fyStartPart, $fyEndPart) = explode('-', $currentFY);
    $fyStartYearInt = 2000 + intval($fyStartPart);

    include_once __DIR__ . '/includes/fy_functions.php';
    $availableFYs = array_reverse(fyList()); // same years as the header switcher, newest first

    $dateCondInvoice = "1=1";
    $dateCondPayment = "1=1";
    $dateCondPO = "1=1";
    $dateCondProposal = "1=1";

    if ($periodFilter === 'this_month') {
        $today = date('Y-m-d');
        $currentMonthStart = date('Y-m-01');
        $currentMonthEnd = date('Y-m-t');
        if ($today >= $fyStartDateStr && $today <= $fyEndDateStr) {
            $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$currentMonthStart' AND COALESCE(invoice_date, DATE(created_at)) <= '$currentMonthEnd'";
            $dateCondPayment = "payment_date >= '$currentMonthStart' AND payment_date <= '$currentMonthEnd'";
            $dateCondPO = "po_date >= '$currentMonthStart' AND po_date <= '$currentMonthEnd'";
            $dateCondProposal = "created_at >= '$currentMonthStart 00:00:00' AND created_at <= '$currentMonthEnd 23:59:59'";
            $billingCardTitle = "Billing (This Month)";
            $collectionCardTitle = "Collection (This Month)";
        } else {
            $aprilStart = "$selectedStartYear-04-01";
            $aprilEnd = "$selectedStartYear-04-30";
            $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$aprilStart' AND COALESCE(invoice_date, DATE(created_at)) <= '$aprilEnd'";
            $dateCondPayment = "payment_date >= '$aprilStart' AND payment_date <= '$aprilEnd'";
            $dateCondPO = "po_date >= '$aprilStart' AND po_date <= '$aprilEnd'";
            $dateCondProposal = "created_at >= '$aprilStart 00:00:00' AND created_at <= '$aprilEnd 23:59:59'";
            $billingCardTitle = "Billing (April $selectedStartYear)";
            $collectionCardTitle = "Collection (April $selectedStartYear)";
        }
    } elseif ($periodFilter === 'last_month') {
        $today = date('Y-m-d');
        $lastMonthStart = date('Y-m-d', strtotime('first day of last month'));
        $lastMonthEnd = date('Y-m-d', strtotime('last day of last month'));
        if ($today >= $fyStartDateStr && $today <= $fyEndDateStr) {
            $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$lastMonthStart' AND COALESCE(invoice_date, DATE(created_at)) <= '$lastMonthEnd'";
            $dateCondPayment = "payment_date >= '$lastMonthStart' AND payment_date <= '$lastMonthEnd'";
            $dateCondPO = "po_date >= '$lastMonthStart' AND po_date <= '$lastMonthEnd'";
            $dateCondProposal = "created_at >= '$lastMonthStart 00:00:00' AND created_at <= '$lastMonthEnd 23:59:59'";
            $billingCardTitle = "Billing (Last Month)";
            $collectionCardTitle = "Collection (Last Month)";
        } else {
            $mayStart = "$selectedStartYear-05-01";
            $mayEnd = "$selectedStartYear-05-31";
            $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$mayStart' AND COALESCE(invoice_date, DATE(created_at)) <= '$mayEnd'";
            $dateCondPayment = "payment_date >= '$mayStart' AND payment_date <= '$mayEnd'";
            $dateCondPO = "po_date >= '$mayStart' AND po_date <= '$mayEnd'";
            $dateCondProposal = "created_at >= '$mayStart 00:00:00' AND created_at <= '$mayEnd 23:59:59'";
            $billingCardTitle = "Billing (May $selectedStartYear)";
            $collectionCardTitle = "Collection (May $selectedStartYear)";
        }
    } elseif ($periodFilter === 'this_quarter') {
        $today = date('Y-m-d');
        if ($today >= $fyStartDateStr && $today <= $fyEndDateStr) {
            $dateCondInvoice = "QUARTER(COALESCE(invoice_date, DATE(created_at))) = QUARTER(CURDATE()) AND YEAR(COALESCE(invoice_date, DATE(created_at))) = YEAR(CURDATE())";
            $dateCondPayment = "QUARTER(payment_date) = QUARTER(CURDATE()) AND YEAR(payment_date) = YEAR(CURDATE())";
            $dateCondPO = "QUARTER(po_date) = QUARTER(CURDATE()) AND YEAR(po_date) = YEAR(CURDATE())";
            $dateCondProposal = "QUARTER(created_at) = QUARTER(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())";
            $billingCardTitle = "Billing (This Quarter)";
            $collectionCardTitle = "Collection (This Quarter)";
        } else {
            $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$fyStartDateStr' AND COALESCE(invoice_date, DATE(created_at)) <= '$selectedStartYear-06-30'";
            $dateCondPayment = "payment_date >= '$fyStartDateStr' AND payment_date <= '$selectedStartYear-06-30'";
            $dateCondPO = "po_date >= '$fyStartDateStr' AND po_date <= '$selectedStartYear-06-30'";
            $dateCondProposal = "created_at >= '$fyStartDateStr 00:00:00' AND created_at <= '$selectedStartYear-06-30 23:59:59'";
            $billingCardTitle = "Billing (Q1 FY $selectedFY)";
            $collectionCardTitle = "Collection (Q1 FY $selectedFY)";
        }
    } elseif ($periodFilter === 'this_year') {
        $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$fyStartDateStr' AND COALESCE(invoice_date, DATE(created_at)) <= '$fyEndDateStr'";
        $dateCondPayment = "payment_date >= '$fyStartDateStr' AND payment_date <= '$fyEndDateStr'";
        $dateCondPO = "po_date >= '$fyStartDateStr' AND po_date <= '$fyEndDateStr'";
        $dateCondProposal = "created_at >= '$fyStartDateStr 00:00:00' AND created_at <= '$fyEndDateStr 23:59:59'";
        $billingCardTitle = "Billing (FY 20$selectedStartPart-20$selectedEndPart)";
        $collectionCardTitle = "Collection (FY 20$selectedStartPart-20$selectedEndPart)";
    } elseif ($periodFilter === 'custom' && !empty($fromDate) && !empty($toDate)) {
        $dateCondInvoice = "COALESCE(invoice_date, DATE(created_at)) >= '$fromDate' AND COALESCE(invoice_date, DATE(created_at)) <= '$toDate'";
        $dateCondPayment = "payment_date >= '$fromDate' AND payment_date <= '$toDate'";
        $dateCondPO = "po_date >= '$fromDate' AND po_date <= '$toDate'";
        $dateCondProposal = "created_at >= '$fromDate 00:00:00' AND created_at <= '$toDate 23:59:59'";
        $billingCardTitle = "Billing (Custom)";
        $collectionCardTitle = "Collection (Custom)";
    } else {
        $periodFilter = 'all';
        $billingCardTitle = "Billing (All Time)";
        $collectionCardTitle = "Collection (All Time)";
    }

    // Month-wise Billing (Invoiced)
    $activeEntityId = $_SESSION['active_entity_id'] ?? null;
    $entityCondInv = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondPay = $activeEntityId ? " AND entity_id = $activeEntityId" : "";
    $entityCondPO   = $activeEntityId ? " AND entity_id = $activeEntityId" : "";

    $monthlyBillingQuery = $pdo->query("
        SELECT DATE_FORMAT(COALESCE(invoice_date, DATE(created_at)), '%b %Y') as month, SUM(total_amount) as total_billing
        FROM invoices
        WHERE type = 'tax' AND approval_status = 'approved' AND $dateCondInvoice $entityCondInv
        GROUP BY month
        ORDER BY MIN(COALESCE(invoice_date, DATE(created_at))) ASC
    ")->fetchAll();

    // Month-wise Collection (Received)
    $monthlyCollectionQuery = $pdo->query("
        SELECT DATE_FORMAT(payment_date, '%b %Y') as month, SUM(amount) as total_collection
        FROM payments
        WHERE type = 'receivable' AND approval_status = 'approved' AND $dateCondPayment $entityCondPay
        GROUP BY month
        ORDER BY MIN(payment_date) ASC
    ")->fetchAll();

    // Align Billing and Collections
    $billingMap = [];
    foreach ($monthlyBillingQuery as $row) {
        $billingMap[$row['month']] = (float)$row['total_billing'];
    }
    $collectionMap = [];
    foreach ($monthlyCollectionQuery as $row) {
        $collectionMap[$row['month']] = (float)$row['total_collection'];
    }

    $allMonthsData = $pdo->query("
        SELECT month FROM (
            SELECT DATE_FORMAT(COALESCE(invoice_date, DATE(created_at)), '%b %Y') as month, MIN(COALESCE(invoice_date, DATE(created_at))) as min_date FROM invoices WHERE type = 'tax' AND approval_status = 'approved' AND $dateCondInvoice $entityCondInv GROUP BY month
            UNION DISTINCT
            SELECT DATE_FORMAT(payment_date, '%b %Y') as month, MIN(payment_date) as min_date FROM payments WHERE type = 'receivable' AND approval_status = 'approved' AND $dateCondPayment $entityCondPay GROUP BY month
        ) combined
        GROUP BY month
        ORDER BY MIN(min_date) ASC
    ")->fetchAll();

    $monthsList = [];
    $billingList = [];
    $collectionList = [];
    foreach ($allMonthsData as $row) {
        $m = $row['month'];
        $monthsList[] = $m;
        $billingList[] = $billingMap[$m] ?? 0;
        $collectionList[] = $collectionMap[$m] ?? 0;
    }
    $chartMonths = json_encode($monthsList);
    $chartBilling = json_encode($billingList);
    $chartCollection = json_encode($collectionList);

    // Outstanding A/R and A/P totals (all time)
    // A/R = sum of each client's ledger outstanding (tax + printing + mounting invoices less approved receipts),
    // so it matches the client ledgers and carries dues across financial years. One client's advance does not
    // reduce another client's dues.
    $outstandingReceivables = 0.0;
    foreach (dashboardVendorStatements($pdo, $activeEntityId, 'client') as $cs) {
        $outstandingReceivables += max(0, $cs['net_outstanding']);
    }
    $outstandingReceivables = round($outstandingReceivables, 2);

    // A/P = sum of each vendor's ledger outstanding (approved POs with approved vendor invoice + approved printing bills,
    // minus approved payments), so it matches modules/financials/partner_ledger.php. A vendor's advance does not
    // reduce another vendor's dues.
    $outstandingPayables = 0.0;
    foreach (dashboardVendorStatements($pdo, $activeEntityId) as $vs) {
        $outstandingPayables += max(0, $vs['net_outstanding']);
    }
    $outstandingPayables = round($outstandingPayables, 2);

    // Metric cards totals and GST tax breakdown for the selected period
    $billingBreakdown = $pdo->query("
        SELECT 
            COALESCE(SUM(sub_total), 0) as total_taxable,
            COALESCE(SUM(cgst + sgst), 0) as total_cgst_sgst,
            COALESCE(SUM(cgst), 0) as total_cgst,
            COALESCE(SUM(sgst), 0) as total_sgst,
            COALESCE(SUM(igst), 0) as total_igst,
            COALESCE(SUM(total_amount), 0) as total_amount
        FROM invoices 
        WHERE type = 'tax' AND approval_status = 'approved' AND $dateCondInvoice $entityCondInv
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $currentMonthBilling = (float)($billingBreakdown['total_amount'] ?? 0);
    $billingTaxable = (float)($billingBreakdown['total_taxable'] ?? 0);
    $billingCgstSgst = (float)($billingBreakdown['total_cgst_sgst'] ?? 0);
    $billingIgst = (float)($billingBreakdown['total_igst'] ?? 0);
    $billingTotalTax = round($billingCgstSgst + $billingIgst, 2);

    // Collection tax breakdown apportioned from linked invoices
    $dateCondPaymentWithAlias = str_replace('payment_date', 'p.payment_date', $dateCondPayment);
    $entityCondPayWithAlias = $activeEntityId ? " AND p.entity_id = $activeEntityId" : "";

    $collectionBreakdown = $pdo->query("
        SELECT 
            COALESCE(SUM(p.amount), 0) as total_amount,
            COALESCE(SUM(CASE 
                WHEN i.total_amount > 0 THEN ROUND(p.amount * (i.sub_total / i.total_amount), 2)
                ELSE p.amount 
            END), 0) as total_taxable,
            COALESCE(SUM(CASE 
                WHEN i.total_amount > 0 THEN ROUND(p.amount * ((i.cgst + i.sgst) / i.total_amount), 2)
                ELSE 0 
            END), 0) as total_cgst_sgst,
            COALESCE(SUM(CASE 
                WHEN i.total_amount > 0 THEN ROUND(p.amount * (i.igst / i.total_amount), 2)
                ELSE 0 
            END), 0) as total_igst
        FROM payments p
        LEFT JOIN invoices i ON p.invoice_id = i.id
        WHERE p.type = 'receivable' AND p.approval_status = 'approved' AND $dateCondPaymentWithAlias $entityCondPayWithAlias
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    $currentMonthCollection = (float)($collectionBreakdown['total_amount'] ?? 0);
    $collectionTaxable = (float)($collectionBreakdown['total_taxable'] ?? 0);
    $collectionCgstSgst = (float)($collectionBreakdown['total_cgst_sgst'] ?? 0);
    $collectionIgst = (float)($collectionBreakdown['total_igst'] ?? 0);
    $collectionTotalTax = round($collectionCgstSgst + $collectionIgst, 2);

    // Client Receivables List (Top 5)
    $dateCondInvoiceWithAlias = str_replace(
        ['created_at', 'invoice_date'], 
        ['i.created_at', 'i.invoice_date'], 
        $dateCondInvoice
    );
    $dateCondPaymentWithAlias = str_replace('payment_date', 'pay.payment_date', $dateCondPayment);
    $dateCondPOWithAlias = str_replace('po_date', 'po.po_date', $dateCondPO);

    // Client Receivables List (Top 5 Outstanding Dues)
    $entityCondInvAlias = $activeEntityId ? " AND i.entity_id = $activeEntityId" : "";
    $entityCondPayAlias = $activeEntityId ? " AND pay.entity_id = $activeEntityId" : "";
    $entityCondPOAlias  = $activeEntityId ? " AND po.entity_id = $activeEntityId" : "";

    // Client Receivables (Top 5) - same figures as each client's ledger
    $clientReceivables = [];
    foreach (dashboardVendorStatements($pdo, $activeEntityId, 'client') as $cs) {
        if ($cs['net_outstanding'] > 0.009) {
            $clientReceivables[] = [
                'name' => $cs['name'],
                'total_invoiced' => $cs['billed'],
                'total_paid' => $cs['received'],
                'balance_due' => $cs['net_outstanding'],
            ];
        }
    }
    usort($clientReceivables, fn($a, $b) => $b['balance_due'] <=> $a['balance_due']);
    $clientReceivables = array_slice($clientReceivables, 0, 5);

    // Vendor Payables List (Top 5 Outstanding Payables) - same figures as each vendor's ledger
    $vendorPayables = [];
    foreach (dashboardVendorStatements($pdo, $activeEntityId) as $vs) {
        if ($vs['net_outstanding'] > 0.009) {
            $vendorPayables[] = [
                'name' => $vs['name'],
                'total_po' => $vs['billed'],
                'total_paid' => $vs['received'],
                'balance_payable' => $vs['net_outstanding'],
            ];
        }
    }
    usort($vendorPayables, fn($a, $b) => $b['balance_payable'] <=> $a['balance_payable']);
    $vendorPayables = array_slice($vendorPayables, 0, 5);
}

$upcomingMountings = [];
$expiringCampaigns = [];
if ($canViewBookings) {
    // Campaign Operations Radar
    $upcomingMountings = $pdo->query("
        SELECT b.id, b.start_date, b.booking_number, pr.name as client_name,
               DATEDIFF(b.start_date, CURRENT_DATE()) as days_until
        FROM bookings b
        JOIN partners pr ON b.client_id = pr.id
        WHERE b.status IN ('pending', 'mounting') AND b.start_date >= CURRENT_DATE()
        ORDER BY b.start_date ASC
        LIMIT 5
    ")->fetchAll();

    $expiringCampaigns = $pdo->query("
        SELECT b.id, b.end_date, b.booking_number, pr.name as client_name,
               DATEDIFF(b.end_date, CURRENT_DATE()) as days_left
        FROM bookings b
        JOIN partners pr ON b.client_id = pr.id
        WHERE b.status = 'active' AND b.end_date >= CURRENT_DATE()
        ORDER BY b.end_date ASC
        LIMIT 5
    ")->fetchAll();
}

// Landlord radar: rent dues (overdue + next 30 days) and agreements expiring in the next 3 months
include_once __DIR__ . '/includes/landlord_functions.php';
$canViewLandlords = canView('landlords') && landlordTablesReady($pdo);
$landlordDues = [];
$landlordDueTotals = ['overdue' => 0, 'upcoming' => 0];
$landlordExpiring = [];
if ($canViewLandlords) {
    $landlordDues = $pdo->query("
        SELECT d.id, d.due_date, d.amount - d.paid_amount AS balance, l.id AS landlord_id, l.name AS landlord_name, s.site_code,
               DATEDIFF(d.due_date, CURDATE()) AS days
        FROM landlord_dues d
        JOIN landlord_agreements a ON a.id = d.agreement_id
        JOIN landlords l ON l.id = a.landlord_id
        JOIN sites s ON s.id = a.site_id
        WHERE d.status IN ('pending','partial') AND a.status <> 'terminated' AND d.due_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
        ORDER BY d.due_date ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($landlordDues as $ld) {
        $landlordDueTotals[$ld['days'] < 0 ? 'overdue' : 'upcoming'] += $ld['balance'];
    }
    $landlordExpiring = $pdo->query("
        SELECT a.id, a.end_date, a.agreement_no, l.id AS landlord_id, l.name AS landlord_name, s.site_code,
               DATEDIFF(a.end_date, CURDATE()) AS days
        FROM landlord_agreements a
        JOIN landlords l ON l.id = a.landlord_id
        JOIN sites s ON s.id = a.site_id
        WHERE a.status = 'active' AND a.end_date <= DATE_ADD(CURDATE(), INTERVAL 3 MONTH)
        ORDER BY a.end_date ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
}
?>

<style>
.metrics-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1.25rem; margin-bottom: 1.5rem; }
.metric-card { 
    padding: 1.5rem 1.25rem; 
    border-radius: 20px; 
    color: white; 
    position: relative; 
    box-shadow: 0 10px 25px rgba(0,0,0,0.05); 
    border: 1px solid rgba(255,255,255,0.15); 
    transition: transform 0.25s, box-shadow 0.25s; 
}
.metric-card:hover { 
    transform: translateY(-4px); 
    box-shadow: 0 15px 30px rgba(0,0,0,0.1); 
}
.m-content { display: flex; align-items: center; gap: 1.25rem; }
.m-content i { 
    font-size: 1.5rem; 
    background: rgba(255,255,255,0.2); 
    width: 50px; 
    height: 50px; 
    display: flex; 
    align-items: center; 
    justify-content: center; 
    border-radius: 14px; 
}
.m-data span { font-size: 0.75rem; opacity: 0.85; text-transform: uppercase; font-weight: 700; letter-spacing: 0.05em; }
.m-data h3 { font-size: 1.45rem; font-weight: 800; margin: 0; margin-top: 4px; }
.m-mini-badge { position: absolute; top: 12px; right: 12px; padding: 2px 8px; border-radius: 50px; font-size: 0.6rem; font-weight: 800; }

/* GST Hover Popover Styles */
.has-hover-popover {
    position: relative;
    cursor: default;
}
.has-hover-popover:hover {
    z-index: 50;
}
.gst-hover-card {
    position: absolute;
    top: calc(100% + 10px);
    left: 50%;
    transform: translateX(-50%) translateY(6px);
    width: 270px;
    background: #0f172a;
    color: #f8fafc;
    border: 1px solid rgba(255, 255, 255, 0.18);
    border-radius: 14px;
    padding: 12px 14px;
    box-shadow: 0 20px 30px -5px rgba(15, 23, 42, 0.5), 0 0 0 1px rgba(255, 255, 255, 0.1);
    opacity: 0;
    visibility: hidden;
    pointer-events: none;
    transition: opacity 0.2s ease, transform 0.2s ease, visibility 0.2s;
    z-index: 1000;
}
.gst-hover-card::before {
    content: '';
    position: absolute;
    top: -6px;
    left: 50%;
    transform: translateX(-50%) rotate(45deg);
    width: 12px;
    height: 12px;
    background: #0f172a;
    border-top: 1px solid rgba(255, 255, 255, 0.18);
    border-left: 1px solid rgba(255, 255, 255, 0.18);
}
.has-hover-popover:hover .gst-hover-card,
.has-hover-popover:focus-within .gst-hover-card {
    opacity: 1;
    visibility: visible;
    transform: translateX(-50%) translateY(0);
}
.gst-hover-title {
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: #94a3b8;
    margin-bottom: 8px;
    display: flex;
    align-items: center;
    gap: 6px;
}
.gst-hover-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 0.78rem;
    padding: 3px 0;
    color: #e2e8f0;
}
.gst-hover-row span {
    color: #cbd5e1;
    font-weight: 500;
}
.gst-hover-row strong {
    font-weight: 700;
    color: #ffffff;
    font-variant-numeric: tabular-nums;
}
.gst-hover-divider {
    height: 1px;
    background: rgba(255, 255, 255, 0.14);
    margin: 6px 0;
}
.gst-hover-total span {
    font-weight: 700;
    color: #38bdf8;
}
.gst-hover-total strong {
    font-size: 0.85rem;
    font-weight: 800;
    color: #38bdf8;
}

.g-orange-red { background: linear-gradient(135deg, #f43f5e, #e11d48); }
.g-blue { background: linear-gradient(135deg, #4f46e5, #3b82f6); }
.g-violet { background: linear-gradient(135deg, #8b5cf6, #6d28d9); }
.g-emerald { background: linear-gradient(135deg, #10b981, #059669); }
.g-amber { background: linear-gradient(135deg, #f59e0b, #d97706); }
.g-teal { background: linear-gradient(135deg, #0d9488, #0f766e); }

.charts-row { display: grid; grid-template-columns: 2fr 1.1fr; gap: 1.5rem; margin-bottom: 1.5rem; }
.chart-box { 
    background: white; 
    padding: 1.5rem; 
    border-radius: 24px; 
    box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
    border: 1px solid rgba(226, 232, 240, 0.8);
}
.box-header h4 { font-size: 0.95rem; font-weight: 800; color: #0f172a; margin: 0 0 1.25rem 0; border-bottom: 1px solid #f1f5f9; padding-bottom: 0.75rem; }
.chart-wrapper { position: relative; width: 100%; height: 260px; }

.details-row { display: grid; gap: 1.5rem; }
.table-box { 
    background: white; 
    padding: 1.5rem; 
    border-radius: 24px; 
    box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
    border: 1px solid rgba(226, 232, 240, 0.8);
}
.modern-table { width: 100%; border-collapse: collapse; }
.modern-table th { text-align: left; font-size: 0.65rem; color: #94a3b8; padding: 10px 8px; text-transform: uppercase; border-bottom: 1px solid #f1f5f9; letter-spacing: 0.05em; }
.modern-table td { padding: 12px 8px; font-size: 0.75rem; border-bottom: 1px solid #f8fafc; color: #334155; }
.modern-table tr:hover td { background-color: #f8fafc; }

.polished-footer { display: grid; gap: 1.5rem; background: #f1f5f9; padding: 1.5rem; border-radius: 28px; }
.footer-card { background: white; padding: 1.5rem; border-radius: 20px; box-shadow: 0 4px 15px rgba(0,0,0,0.02); }
.footer-card h5 { font-size: 0.85rem; font-weight: 800; margin: 0 0 1.25rem 0; color: #0f172a; display: flex; align-items: center; gap: 8px; }
.client-mini { display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.75rem; }
.c-icon { width: 36px; height: 36px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.9rem; }
.c-info strong { font-size: 0.75rem; display: block; color: #1e293b; }
.a-mini { font-size: 0.7rem; color: #475569; padding-bottom: 8px; border-bottom: 1px solid #f8fafc; margin-bottom: 8px; }
.a-mini span { display: block; font-size: 0.6rem; color: #94a3b8; margin-top: 2px; }
.quick-links a { display: block; background: rgba(255,255,255,0.08); color: white; padding: 12px; border-radius: 12px; text-decoration: none; margin-bottom: 8px; font-size: 0.75rem; font-weight: 700; transition: background 0.2s; }
.quick-links a:hover { background: rgba(255,255,255,0.15); }
@media (max-width: 1024px) {
    .charts-row { grid-template-columns: 1fr !important; }
    .details-row { grid-template-columns: 1fr !important; }
    .polished-footer { grid-template-columns: 1fr !important; }
}
</style>

<div class="dashboard-container" style="padding: 15px; background: #f8fafc; min-height: 100vh;">
    <!-- Dashboard Header Filter Panel -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; flex-wrap: wrap; gap: 1rem;">
        <h3 style="margin: 0; font-size: 1.25rem; font-weight: 800; color: #1e293b;">Performance Overview</h3>
        <?php if ($canViewFinancials): ?>
        <form method="GET" id="filterForm" style="display: flex; align-items: center; gap: 8px; background: white; padding: 6px 12px; border-radius: 12px; box-shadow: 0 4px 12px rgba(0,0,0,0.03); border: 1px solid #e2e8f0; flex-wrap: wrap;">
            <span style="font-size: 0.75rem; font-weight: 700; color: #64748b; display: inline-flex; align-items: center; gap: 5px;"><i class="fas fa-filter" style="color: #4f46e5;"></i> Period:</span>
            <select name="period" id="filter_period" onchange="toggleCustomDates(this.value)" style="font-size: 0.8rem; font-weight: 700; border: none; padding: 2px 24px 2px 8px; border-radius: 6px; cursor: pointer; background: transparent; color: #1e293b; outline: none; font-family: inherit;">
                <option value="this_month" <?php echo $periodFilter === 'this_month' ? 'selected' : ''; ?>>This Month</option>
                <option value="last_month" <?php echo $periodFilter === 'last_month' ? 'selected' : ''; ?>>Last Month</option>
                <option value="this_quarter" <?php echo $periodFilter === 'this_quarter' ? 'selected' : ''; ?>>This Quarter</option>
                <option value="this_year" <?php echo $periodFilter === 'this_year' ? 'selected' : ''; ?>>This Financial Year</option>
                <option value="all" <?php echo $periodFilter === 'all' ? 'selected' : ''; ?>>All Time</option>
                <option value="custom" <?php echo $periodFilter === 'custom' ? 'selected' : ''; ?>>Custom Range</option>
            </select>

            <span style="font-size: 0.75rem; font-weight: 700; color: #64748b; display: inline-flex; align-items: center; gap: 5px; margin-left: 8px; border-left: 1px solid #e2e8f0; padding-left: 8px;"><i class="fas fa-calendar-alt" style="color: #0d9488;"></i> FY:</span>
            <select name="set_fy" onchange="document.getElementById('filterForm').submit()" style="font-size: 0.8rem; font-weight: 700; border: none; padding: 2px 24px 2px 8px; border-radius: 6px; cursor: pointer; background: transparent; color: #1e293b; outline: none; font-family: inherit;">
                <?php foreach ($availableFYs as $fy): ?>
                    <option value="<?php echo $fy; ?>" <?php echo $selectedFY === $fy ? 'selected' : ''; ?>>
                        FY 20<?php echo explode('-', $fy)[0] . '-20' . explode('-', $fy)[1]; ?>
                    </option>
                <?php endforeach; ?>
            </select>
            
            <div id="custom_date_range" style="display: <?php echo $periodFilter === 'custom' ? 'flex' : 'none'; ?>; gap: 8px; align-items: center;">
                <input type="date" name="from_date" value="<?php echo htmlspecialchars($fromDate); ?>" style="font-size: 0.8rem; border: 1px solid #cbd5e1; border-radius: 6px; padding: 2px 6px; font-family: inherit;">
                <span style="font-size: 0.75rem; color: #64748b;">to</span>
                <input type="date" name="to_date" value="<?php echo htmlspecialchars($toDate); ?>" style="font-size: 0.8rem; border: 1px solid #cbd5e1; border-radius: 6px; padding: 2px 6px; font-family: inherit;">
                <button type="submit" class="btn btn-primary" style="padding: 2px 8px; font-size: 0.75rem; height: 24px; border-radius: 6px; background: #0d9488; border-color: #0d9488; font-weight: 700; line-height: 1; display: inline-flex; align-items: center; justify-content: center; box-shadow: none;">Go</button>
            </div>
        </form>
        <script>
        function toggleCustomDates(val) {
            document.getElementById('custom_date_range').style.display = val === 'custom' ? 'flex' : 'none';
            if (val !== 'custom') {
                document.getElementById('filterForm').submit();
            }
        }
        </script>
        <?php endif; ?>
    </div>

    <!-- Row 1: Metrics Row -->
    <div class="metrics-grid">
        <!-- Backlog widget for Admin -->
        <?php if (hasRole('admin')): ?>
        <a href="modules/admin/approvals.php" class="metric-card g-orange-red" id="db-pending-link" style="text-decoration: none;">
            <div class="m-content">
                <i class="fas fa-tasks"></i>
                <div class="m-data">
                    <span>Pending Approvals</span>
                    <h3 id="db-pending-count"><?php echo $pendingCount; ?> Items</h3>
                </div>
            </div>
            <div id="db-pending-badge-container">
                <?php if ($pendingCount > 0): ?>
                    <div class="m-mini-badge" style="background: #ef4444; border: 1px solid white;">Action Required</div>
                <?php endif; ?>
            </div>
        </a>
        <?php endif; ?>

        <?php if ($canViewFinancials): ?>
        <div class="metric-card g-blue has-hover-popover" tabindex="0" title="Taxable: <?php echo formatCurrency($billingTaxable); ?> | CGST+SGST: <?php echo formatCurrency($billingCgstSgst); ?> | IGST: <?php echo formatCurrency($billingIgst); ?> | Total GST: <?php echo formatCurrency($billingTotalTax); ?> | Total Billing: <?php echo formatCurrency($currentMonthBilling); ?>">
            <div class="m-content">
                <i class="fas fa-chart-bar"></i>
                <div class="m-data">
                    <span><?php echo $billingCardTitle; ?></span>
                    <h3><?php echo formatCurrency($currentMonthBilling); ?></h3>
                </div>
            </div>
            <div class="m-mini-badge" style="background: rgba(255,255,255,0.2); cursor: help;"><i class="fas fa-info-circle"></i> Tax Info</div>
            <div class="gst-hover-card">
                <div class="gst-hover-title"><i class="fas fa-receipt"></i> <?php echo htmlspecialchars($billingCardTitle); ?> Tax Breakdown</div>
                <div class="gst-hover-row">
                    <span>Total Taxable Amount</span>
                    <strong><?php echo formatCurrency($billingTaxable); ?></strong>
                </div>
                <div class="gst-hover-row">
                    <span>Total CGST + SGST</span>
                    <strong><?php echo formatCurrency($billingCgstSgst); ?></strong>
                </div>
                <div class="gst-hover-row">
                    <span>Total IGST</span>
                    <strong><?php echo formatCurrency($billingIgst); ?></strong>
                </div>
                <div class="gst-hover-row" style="color: #67e8f9; font-weight: 700; border-top: 1px dashed rgba(255,255,255,0.2); padding-top: 4px; margin-top: 4px;">
                    <span style="color: #67e8f9;">Total Tax (GST)</span>
                    <strong style="color: #67e8f9;"><?php echo formatCurrency($billingTotalTax); ?></strong>
                </div>
                <div class="gst-hover-divider"></div>
                <div class="gst-hover-row gst-hover-total">
                    <span>Total Billing</span>
                    <strong><?php echo formatCurrency($currentMonthBilling); ?></strong>
                </div>
            </div>
        </div>

        <div class="metric-card g-emerald has-hover-popover" tabindex="0" title="Taxable: <?php echo formatCurrency($collectionTaxable); ?> | CGST+SGST: <?php echo formatCurrency($collectionCgstSgst); ?> | IGST: <?php echo formatCurrency($collectionIgst); ?> | Total GST: <?php echo formatCurrency($collectionTotalTax); ?> | Total Collection: <?php echo formatCurrency($currentMonthCollection); ?>">
            <div class="m-content">
                <i class="fas fa-hand-holding-usd"></i>
                <div class="m-data">
                    <span><?php echo $collectionCardTitle; ?></span>
                    <h3><?php echo formatCurrency($currentMonthCollection); ?></h3>
                </div>
            </div>
            <div class="m-mini-badge" style="background: rgba(255,255,255,0.2); cursor: help;"><i class="fas fa-info-circle"></i> Tax Info</div>
            <div class="gst-hover-card">
                <div class="gst-hover-title"><i class="fas fa-coins"></i> <?php echo htmlspecialchars($collectionCardTitle); ?> Tax Breakdown</div>
                <div class="gst-hover-row">
                    <span>Total Taxable Amount</span>
                    <strong><?php echo formatCurrency($collectionTaxable); ?></strong>
                </div>
                <div class="gst-hover-row">
                    <span>Total CGST + SGST</span>
                    <strong><?php echo formatCurrency($collectionCgstSgst); ?></strong>
                </div>
                <div class="gst-hover-row">
                    <span>Total IGST</span>
                    <strong><?php echo formatCurrency($collectionIgst); ?></strong>
                </div>
                <div class="gst-hover-row" style="color: #6ee7b7; font-weight: 700; border-top: 1px dashed rgba(255,255,255,0.2); padding-top: 4px; margin-top: 4px;">
                    <span style="color: #6ee7b7;">Total Tax (GST)</span>
                    <strong style="color: #6ee7b7;"><?php echo formatCurrency($collectionTotalTax); ?></strong>
                </div>
                <div class="gst-hover-divider"></div>
                <div class="gst-hover-row gst-hover-total">
                    <span>Total Collection</span>
                    <strong><?php echo formatCurrency($currentMonthCollection); ?></strong>
                </div>
            </div>
        </div>

        <div class="metric-card g-amber">
            <div class="m-content">
                <i class="fas fa-balance-scale"></i>
                <div class="m-data" style="width: 100%;">
                    <span>A/R vs A/P Outstanding</span>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 4px;">
                        <span style="font-size: 0.8rem; font-weight: 800; color: #fff;">Client (AR): <?php echo formatCurrency($outstandingReceivables); ?></span>
                        <span style="font-size: 0.8rem; font-weight: 800; color: #ffe4e6;">Vendor (AP): <?php echo formatCurrency($outstandingPayables); ?></span>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <?php if ($canViewInventory): ?>
        <div class="metric-card g-teal">
            <div class="m-content">
                <i class="fas fa-map-marker-alt"></i>
                <div class="m-data">
                    <span>Site Occupancy</span>
                    <h3><?php echo $bookedSites; ?> / <?php echo $totalSites; ?></h3>
                </div>
            </div>
            <div class="m-mini-badge" style="background: rgba(255,255,255,0.25);"><?php echo number_format(($bookedSites / $totalSites) * 100, 1); ?>%</div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Row 2: Charts -->
    <div class="charts-row" style="<?php echo !$canViewFinancials ? 'grid-template-columns: 1fr;' : ''; ?>">
        <?php if ($canViewFinancials): ?>
        <div class="chart-box main-chart">
            <div class="box-header">
                <h4>Billing vs Collection Trends (Month-Wise)</h4>
            </div>
            <div class="chart-wrapper">
                <canvas id="cashflowChart"></canvas>
            </div>
        </div>
        <?php endif; ?>
        
        <?php if ($canViewInventory): ?>
        <div class="chart-box mini-chart">
            <div class="box-header">
                <h4>Media Type Distribution</h4>
            </div>
            <div class="chart-wrapper">
                <canvas id="typeChart"></canvas>
            </div>
            <?php
            $typeData = $pdo->query("SELECT type, COUNT(*) as count FROM sites GROUP BY type")->fetchAll();
            $typeLabels = json_encode(array_column($typeData, 'type'));
            $typeCounts = json_encode(array_column($typeData, 'count'));
            ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Row 3: Client Receivables, Vendor Payables & Profitability (In Short) -->
    <?php if ($canViewFinancials): ?>
    <div class="details-row" style="grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); margin-bottom: 1.5rem;">
        <!-- Client Receivables (In Short) -->
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <h4>Client Receivables (In Short)</h4>
                <span style="font-size: 0.65rem; background: #e0f2fe; color: #0369a1; padding: 2px 8px; border-radius: 50px; font-weight: 700;">Top Due</span>
            </div>
            <table class="modern-table">
                <thead>
                    <tr>
                        <th>Client</th>
                        <th style="text-align: right;">Invoiced</th>
                        <th style="text-align: right;">Paid</th>
                        <th style="text-align: right;">Outstanding</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($clientReceivables)): ?>
                        <tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 20px;">No outstanding client receivables.</td></tr>
                    <?php else: ?>
                        <?php foreach($clientReceivables as $cr): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars(htmlspecialchars_decode($cr['name']), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                            <td style="text-align: right; color: #64748b;"><?php echo formatCurrency($cr['total_invoiced']); ?></td>
                            <td style="text-align: right; color: #10b981;"><?php echo formatCurrency($cr['total_paid']); ?></td>
                            <td style="text-align: right; color: #ef4444; font-weight: 800;"><?php echo formatCurrency($cr['balance_due']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Vendor Payables (In Short) -->
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h4 style="margin: 0;">Vendor Payables (In Short)</h4>
                    <span style="font-size: 0.65rem; color: #64748b; font-weight: 600;">Approved vendor bills (matches ledger)</span>
                </div>
                <span style="font-size: 0.65rem; background: #fef3c7; color: #b45309; padding: 2px 8px; border-radius: 50px; font-weight: 700;">Top Payable</span>
            </div>
            <table class="modern-table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th style="text-align: right;">PO Total</th>
                        <th style="text-align: right;">Disbursed</th>
                        <th style="text-align: right;">Outstanding</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($vendorPayables)): ?>
                        <tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 20px;">No outstanding vendor payables.</td></tr>
                    <?php else: ?>
                        <?php foreach($vendorPayables as $vp): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars(htmlspecialchars_decode($vp['name']), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                            <td style="text-align: right; color: #64748b;"><?php echo formatCurrency($vp['total_po']); ?></td>
                            <td style="text-align: right; color: #10b981;"><?php echo formatCurrency($vp['total_paid']); ?></td>
                            <td style="text-align: right; color: #f59e0b; font-weight: 800;"><?php echo formatCurrency($vp['balance_payable']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Vendor Site Profitability % (In Short) -->
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h4 style="margin: 0;">Vendor Site Profitability (In Short)</h4>
                    <span style="font-size: 0.65rem; color: #64748b; font-weight: 600;">Settled Margins (Approved Vendor Invoices)</span>
                </div>
                <span style="font-size: 0.65rem; background: #ecfdf5; color: #047857; padding: 2px 8px; border-radius: 50px; font-weight: 700;">Top Margins</span>
            </div>
            <table class="modern-table">
                <thead>
                    <tr>
                        <th>Vendor</th>
                        <th style="text-align: right;">Sales</th>
                        <th style="text-align: right;">Profit</th>
                        <th style="text-align: right;">Margin %</th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $entityCondBookAlias = $activeEntityId ? " AND b.entity_id = $activeEntityId" : "";
                    $dateCondBookWithAlias = str_replace(['created_at', 'invoice_date'], ['b.created_at', 'b.created_at'], $dateCondInvoice);
                    
                    $vendorProfitability = $pdo->query("
                        SELECT 
                            p.name as vendor_name,
                            COALESCE(SUM(bi.amount), 0) as total_revenue,
                            COALESCE(SUM(bi.amount - (COALESCE(bi.purchase_amount, 0) + COALESCE(bi.printing_amount, 0) + COALESCE(bi.mounting_amount, 0))), 0) as total_profit,
                            CASE 
                                WHEN SUM(bi.amount) > 0 THEN (SUM(bi.amount - (COALESCE(bi.purchase_amount, 0) + COALESCE(bi.printing_amount, 0) + COALESCE(bi.mounting_amount, 0))) / SUM(bi.amount)) * 100 
                                ELSE 0 
                            END as profit_margin
                        FROM partners p
                        JOIN sites s ON s.vendor_id = p.id
                        JOIN booking_items bi ON bi.site_id = s.id
                        JOIN bookings b ON bi.booking_id = b.id
                        JOIN purchase_orders po ON po.campaign_id = b.id 
                                               AND po.vendor_id = p.id 
                                               AND po.approval_status = 'approved' 
                                               AND po.vendor_invoice_approval_status = 'approved'
                                               AND po.vendor_invoice_no IS NOT NULL 
                                               AND po.vendor_invoice_no != ''
                        WHERE p.type = 'vendor' 
                          AND b.status != 'cancelled'
                          $entityCondBookAlias
                          AND $dateCondBookWithAlias
                        GROUP BY p.id, p.name
                        HAVING total_revenue > 0
                        ORDER BY total_profit DESC
                        LIMIT 5
                    ")->fetchAll();
                    
                    if (empty($vendorProfitability)): ?>
                        <tr><td colspan="4" style="text-align: center; color: #94a3b8; padding: 20px;">No invoiced vendor site bookings recorded.</td></tr>
                    <?php else: ?>
                        <?php foreach($vendorProfitability as $vp): 
                            $margin = (float)$vp['profit_margin'];
                            $badgeColor = $margin >= 20 ? '#10b981' : ($margin >= 10 ? '#f59e0b' : '#ef4444');
                            $bgColor = $margin >= 20 ? '#ecfdf5' : ($margin >= 10 ? '#fffbeb' : '#fef2f2');
                        ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars(htmlspecialchars_decode($vp['vendor_name']), ENT_QUOTES, 'UTF-8'); ?></strong></td>
                            <td style="text-align: right; color: #64748b;"><?php echo formatCurrency($vp['total_revenue']); ?></td>
                            <td style="text-align: right; color: #10b981; font-weight: 700;"><?php echo formatCurrency($vp['total_profit']); ?></td>
                            <td style="text-align: right;">
                                <span style="background: <?php echo $bgColor; ?>; color: <?php echo $badgeColor; ?>; padding: 2px 6px; border-radius: 6px; font-weight: 800; font-size: 0.7rem;">
                                    <?php echo number_format($margin, 1); ?>%
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Row 3b: Top 10 own (HA) and traded (TA) sites by profit-on-cost margin, selected FY -->
    <?php if ($canViewFinancials):
        include_once __DIR__ . '/includes/site_profit_functions.php';
        $tsFrom = $fyStartDateStr; $tsTo = $fyEndDateStr;
        $topSiteGroups = [
            'HA' => ['title' => 'Top 10 Own Sites (HA)', 'rows' => getTopSites($pdo, 'HA', 10, $tsFrom, $tsTo)],
            'TA' => ['title' => 'Top 10 Traded Sites (TA)', 'rows' => getTopSites($pdo, 'TA', 10, $tsFrom, $tsTo)],
        ];
        $tsThumbs = siteThumbs($pdo, array_merge(array_column($topSiteGroups['HA']['rows'], 'id'), array_column($topSiteGroups['TA']['rows'], 'id')));
    ?>
    <div class="details-row" style="grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); margin-bottom: 1.5rem;">
        <?php foreach ($topSiteGroups as $tsType => $tsGroup): ?>
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h4 style="margin: 0;"><?php echo $tsGroup['title']; ?></h4>
                    <span style="font-size: 0.65rem; color: #64748b; font-weight: 600;">Margin = profit ÷ site cost, highest first · FY <?php echo htmlspecialchars($selectedFY); ?></span>
                </div>
                <a href="<?php echo BASE_URL; ?>modules/financials/site_profitability.php?owner=<?php echo $tsType; ?>&period=custom&from=<?php echo $tsFrom; ?>&to=<?php echo $tsTo; ?>" style="font-size: 0.7rem; font-weight: 700; color: #0f766e; text-decoration: none;">View all &rarr;</a>
            </div>
            <table class="modern-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Site</th>
                        <th style="text-align: right;">Revenue</th>
                        <th style="text-align: right;">Cost</th>
                        <th style="text-align: right;">Profit</th>
                        <th style="text-align: right;">Margin</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tsGroup['rows'])): ?>
                        <tr><td colspan="6" style="text-align: center; color: #94a3b8; padding: 20px;">No site activity in this FY.</td></tr>
                    <?php else: foreach ($tsGroup['rows'] as $tsI => $ts): $tsPos = $ts['profit'] >= 0;
                        $tsUrl = BASE_URL . 'modules/inventory/site_financials.php?id=' . (int)$ts['id'] . '&from_date=' . $tsFrom . '&to_date=' . $tsTo; ?>
                        <tr>
                            <td style="font-weight: 800; color: #64748b;"><?php echo $tsI + 1; ?></td>
                            <td>
                              <div style="display: flex; gap: 10px; align-items: flex-start;">
                                <a href="<?php echo htmlspecialchars($tsUrl); ?>" title="Open site P&amp;L" style="flex: 0 0 auto;">
                                    <?php if (!empty($tsThumbs[$ts['id']])): ?>
                                    <img src="<?php echo htmlspecialchars($tsThumbs[$ts['id']]); ?>" alt="" loading="lazy" style="width: 64px; height: 46px; object-fit: cover; border-radius: 6px; border: 1px solid #e2e8f0; display: block;">
                                    <?php else: ?>
                                    <span style="width: 64px; height: 46px; border-radius: 6px; background: #f1f5f9; color: #cbd5e1; display: flex; align-items: center; justify-content: center;"><i class="fas fa-image"></i></span>
                                    <?php endif; ?>
                                </a>
                                <div>
                                <a href="<?php echo htmlspecialchars($tsUrl); ?>" style="font-weight: 700; color: #0f766e; text-decoration: none;"><?php echo htmlspecialchars($ts['site_code']); ?></a>
                                <div style="font-size: 0.68rem; color: #64748b;"><?php echo htmlspecialchars($ts['name']); ?></div>
                                <?php
                                // Location line: the location text (when it says more than the name), then city and district
                                $tsLoc = trim((string)($ts['location'] ?? ''));
                                $tsPlace = array_values(array_unique(array_filter([trim((string)($ts['city'] ?? '')), trim((string)($ts['district'] ?? ''))]), SORT_REGULAR));
                                if (count($tsPlace) === 2 && strcasecmp($tsPlace[0], $tsPlace[1]) === 0) array_pop($tsPlace);
                                $tsParts = array_filter([strcasecmp($tsLoc, trim((string)$ts['name'])) === 0 ? '' : $tsLoc, implode(', ', $tsPlace)]);
                                if ($tsParts): ?>
                                <div style="font-size: 0.64rem; color: #94a3b8; margin-top: 2px;"><i class="fas fa-map-marker-alt" style="margin-right: 3px;"></i><?php echo htmlspecialchars(implode(' · ', $tsParts)); ?></div>
                                <?php endif; ?>
                                <?php if ($tsType === 'TA' && !empty($ts['vendor_name'])): ?>
                                <div style="font-size: 0.64rem; color: #7c3aed; font-weight: 600; margin-top: 2px;"><i class="fas fa-handshake" style="margin-right: 3px;"></i>Co-vendor: <?php echo htmlspecialchars($ts['vendor_name']); ?></div>
                                <?php endif; ?>
                                </div>
                              </div>
                            </td>
                            <td style="text-align: right; color: #64748b;"><?php echo formatCurrency($ts['revenue']); ?></td>
                            <td style="text-align: right; color: #64748b;"><?php echo formatCurrency($ts['cost']); ?></td>
                            <td style="text-align: right; font-weight: 700; color: <?php echo $tsPos ? '#10b981' : '#ef4444'; ?>;"><?php echo formatCurrency($ts['profit']); ?></td>
                            <td style="text-align: right; font-weight: 700; color: <?php echo $ts['markup'] === null ? '#94a3b8' : ($ts['markup'] >= 0 ? '#10b981' : '#ef4444'); ?>;"><?php echo $ts['markup'] === null ? '<span title="No cost recorded for this site in the FY">No cost</span>' : number_format($ts['markup'], 1) . '%'; ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (canView('leads') || in_array($_SESSION['user_role'] ?? '', ['admin', 'manager'])): ?>
    <!-- Lead Follow-ups Summary Card -->
    <div class="table-box" style="margin-bottom: 1.5rem;">
        <div class="box-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">
            <h4 style="margin: 0;"><i class="fas fa-bell" style="color: #0d9488;"></i> Lead Follow-ups</h4>
            <a href="modules/leads/followups.php" style="font-size: 0.75rem; text-decoration: none; color: #0d9488; font-weight: 700;">Open Follow-ups <i class="fas fa-arrow-right"></i></a>
        </div>
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 0.75rem;">
            <a href="modules/leads/followups.php?scope=overdue" style="text-decoration:none; background:#fef2f2; border:1px solid #fecaca; border-radius:12px; padding:0.75rem 1rem;">
                <div style="font-size:0.7rem; font-weight:800; color:#b91c1c; text-transform:uppercase;">Overdue</div>
                <div id="dashLeadOverdue" style="font-size:1.35rem; font-weight:800; color:#dc2626; margin-top:2px;">-</div>
            </a>
            <a href="modules/leads/followups.php?scope=today" style="text-decoration:none; background:#eff6ff; border:1px solid #bfdbfe; border-radius:12px; padding:0.75rem 1rem;">
                <div style="font-size:0.7rem; font-weight:800; color:#1d4ed8; text-transform:uppercase;">Today</div>
                <div id="dashLeadToday" style="font-size:1.35rem; font-weight:800; color:#2563eb; margin-top:2px;">-</div>
            </a>
            <a href="modules/leads/followups.php?scope=upcoming" style="text-decoration:none; background:#f0fdfa; border:1px solid #99f6e4; border-radius:12px; padding:0.75rem 1rem;">
                <div style="font-size:0.7rem; font-weight:800; color:#0f766e; text-transform:uppercase;">Next 7 Days</div>
                <div id="dashLeadNext7" style="font-size:1.35rem; font-weight:800; color:#0d9488; margin-top:2px;">-</div>
            </a>
            <a href="modules/leads/index.php" style="text-decoration:none; background:#f8fafc; border:1px solid #e2e8f0; border-radius:12px; padding:0.75rem 1rem;">
                <div style="font-size:0.7rem; font-weight:800; color:#475569; text-transform:uppercase;">New Today</div>
                <div id="dashLeadNew" style="font-size:1.35rem; font-weight:800; color:#0f172a; margin-top:2px;">-</div>
            </a>
        </div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        fetch('ajax/leads.php?action=counts')
            .then(r => r.json())
            .then(res => {
                if (!res || !res.success) return;
                const c = res.all || res.mine || {};
                const elO = document.getElementById('dashLeadOverdue');
                const elT = document.getElementById('dashLeadToday');
                const elN = document.getElementById('dashLeadNext7');
                const elNew = document.getElementById('dashLeadNew');
                if (elO) elO.textContent = c.overdue ?? 0;
                if (elT) elT.textContent = c.today ?? 0;
                if (elN) elN.textContent = c.next_7_days ?? 0;
                if (elNew) elNew.textContent = (c.new_today ?? c.new_leads) ?? 0;
            })
            .catch(() => {});
    });
    </script>
    <?php endif; ?>

    <!-- Row 4: Pending Backlog Feed & Campaign Operations Radar -->
    <div class="details-row" style="grid-template-columns: <?php echo hasRole('admin') ? '1.2fr 1fr' : '1fr'; ?>; margin-bottom: 1.5rem;">
        <!-- Pending Approvals Feed -->
        <?php if (hasRole('admin')): ?>
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <h4>Pending Approvals Quick Feed</h4>
                <a href="modules/admin/approvals.php" style="font-size: 0.75rem; text-decoration: none; color: #4f46e5; font-weight: 700;">View Queue <i class="fas fa-arrow-right"></i></a>
            </div>
            <table class="modern-table">
                <thead>
                    <tr>
                        <th>Type</th>
                        <th>Ref Number</th>
                        <th>Requested Date</th>
                        <th style="text-align: right;">Amount</th>
                        <th style="text-align: center;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($pendingFeed)): ?>
                        <tr><td colspan="5" style="text-align: center; color: #94a3b8; padding: 20px;">No pending approvals in queue.</td></tr>
                    <?php else: ?>
                        <?php foreach($pendingFeed as $pf): ?>
                        <tr>
                            <td>
                                <span class="badge" style="background: <?php 
                                    echo $pf['type'] === 'Invoice' ? '#f3e8ff; color: #7e22ce;' : 
                                        ($pf['type'] === 'PO' ? '#fee2e2; color: #dc2626;' : 
                                        ($pf['type'] === 'Proposal' ? '#fef3c7; color: #d97706;' : 
                                        ($pf['type'] === 'Payment' ? '#ecfdf5; color: #059669;' : '#e0f2fe; color: #0284c7;')));
                                ?>; border-radius: 6px; padding: 2px 8px; font-weight: 700; font-size: 0.65rem;">
                                    <?php echo $pf['type']; ?>
                                </span>
                            </td>
                            <td>
                                <strong><?php echo $pf['ref_no']; ?></strong>
                                <?php if (!empty($pf['entity_name'])): ?>
                                    <div style="font-size: 0.65rem; color: #0d9488; font-weight: 700; margin-top: 2px;">
                                        <i class="fas fa-building" style="font-size: 0.6rem;"></i> <?php echo htmlspecialchars($pf['entity_name']); ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td style="color: #64748b;"><?php echo date('d M Y', strtotime($pf['created_at'])); ?></td>
                            <td style="text-align: right; font-weight: 700;"><?php echo $pf['amount'] > 0 ? formatCurrency($pf['amount']) : '-'; ?></td>
                            <td style="text-align: center;">
                                <a href="modules/admin/approvals.php?tab=<?php echo $pf['tab']; ?>" class="btn btn-primary" style="padding: 2px 10px; font-size: 0.65rem; border-radius: 6px; text-decoration: none;"><i class="fas fa-eye"></i> Review</a>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Campaign Operations Radar -->
        <?php if ($canViewBookings): ?>
        <div class="table-box">
            <div class="box-header">
                <h4>Campaign Operations Radar</h4>
            </div>
            <div style="display: flex; flex-direction: column; gap: 1rem;">
                <!-- Section 1: Upcoming Starts -->
                <div>
                    <h5 style="font-size: 0.75rem; text-transform: uppercase; color: #64748b; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;"><i class="fas fa-play-circle" style="color: #10b981;"></i> Upcoming Mountings (Starts)</h5>
                    <div style="display: flex; flex-direction: column; gap: 6px;">
                        <?php if (empty($upcomingMountings)): ?>
                            <div style="font-size: 0.7rem; color: #94a3b8; background: #f8fafc; padding: 8px; border-radius: 8px;">No campaigns starting in the next 7 days.</div>
                        <?php else: ?>
                            <?php foreach($upcomingMountings as $um): ?>
                            <div style="display: flex; justify-content: space-between; align-items: center; background: #f8fafc; padding: 8px; border-radius: 8px;">
                                <div style="font-size: 0.7rem; color: #1e293b;">
                                    <strong><?php echo htmlspecialchars(htmlspecialchars_decode($um['client_name']), ENT_QUOTES, 'UTF-8'); ?></strong> 
                                    <span style="color: #64748b;">(<?php echo $um['booking_number']; ?>)</span>
                                </div>
                                <span style="font-size: 0.65rem; background: #ecfdf5; color: #047857; padding: 2px 8px; border-radius: 40px; font-weight: 700;">
                                    <?php echo $um['days_until'] == 0 ? 'Starts Today' : 'In ' . $um['days_until'] . ' days'; ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Section 2: Expirations -->
                <div>
                    <h5 style="font-size: 0.75rem; text-transform: uppercase; color: #64748b; margin-bottom: 8px; display: flex; align-items: center; gap: 6px;"><i class="fas fa-stop-circle" style="color: #ef4444;"></i> Expiring Campaigns (Ends)</h5>
                    <div style="display: flex; flex-direction: column; gap: 6px;">
                        <?php if (empty($expiringCampaigns)): ?>
                            <div style="font-size: 0.7rem; color: #94a3b8; background: #f8fafc; padding: 8px; border-radius: 8px;">No active campaigns ending in the next 15 days.</div>
                        <?php else: ?>
                            <?php foreach($expiringCampaigns as $ec): ?>
                            <div style="display: flex; justify-content: space-between; align-items: center; background: #f8fafc; padding: 8px; border-radius: 8px;">
                                <div style="font-size: 0.7rem; color: #1e293b;">
                                    <strong><?php echo htmlspecialchars(htmlspecialchars_decode($ec['client_name']), ENT_QUOTES, 'UTF-8'); ?></strong> 
                                    <span style="color: #64748b;">(<?php echo $ec['booking_number']; ?>)</span>
                                </div>
                                <span style="font-size: 0.65rem; background: #fef2f2; color: #b91c1c; padding: 2px 8px; border-radius: 40px; font-weight: 700;">
                                    <?php echo $ec['days_left'] == 0 ? 'Ends Today' : 'Ends in ' . $ec['days_left'] . ' days'; ?>
                                </span>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <!-- Row 4b: Landlord Radar (self-site rent dues and agreement expiries) -->
    <?php if ($canViewLandlords): ?>
    <div class="details-row" style="grid-template-columns: 1fr 1fr; margin-bottom: 1.5rem;">
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <h4><i class="fas fa-house-user" style="color: #0f766e;"></i> Landlord Rent Dues</h4>
                <a href="modules/landlords/dues.php?period=next_30" style="font-size: 0.75rem; text-decoration: none; color: #4f46e5; font-weight: 700;">View all <i class="fas fa-arrow-right"></i></a>
            </div>
            <div style="display: flex; gap: 0.5rem; margin-bottom: 0.75rem; flex-wrap: wrap;">
                <a href="modules/landlords/dues.php?period=overdue" style="text-decoration: none; font-size: 0.7rem; font-weight: 800; background: #fef2f2; color: #b91c1c; padding: 4px 10px; border-radius: 40px;">Overdue <?php echo formatCurrency($landlordDueTotals['overdue']); ?></a>
                <a href="modules/landlords/dues.php?period=next_30" style="text-decoration: none; font-size: 0.7rem; font-weight: 800; background: #fffbeb; color: #b45309; padding: 4px 10px; border-radius: 40px;">Next 30 days <?php echo formatCurrency($landlordDueTotals['upcoming']); ?></a>
            </div>
            <div style="display: flex; flex-direction: column; gap: 6px;">
                <?php if (empty($landlordDues)): ?>
                    <div style="font-size: 0.7rem; color: #94a3b8; background: #f8fafc; padding: 8px; border-radius: 8px;">No landlord rent due in the next 30 days.</div>
                <?php else: foreach (array_slice($landlordDues, 0, 6) as $ld):
                    $late = $ld['days'] < 0; ?>
                    <a href="modules/landlords/view.php?id=<?php echo (int)$ld['landlord_id']; ?>&pay=<?php echo (int)$ld['id']; ?>#dues" style="text-decoration: none; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; padding: 8px; border-radius: 8px;">
                        <div style="font-size: 0.7rem; color: #1e293b;">
                            <strong><?php echo htmlspecialchars($ld['landlord_name']); ?></strong>
                            <span style="color: #64748b;">(<?php echo htmlspecialchars($ld['site_code']); ?>) · <?php echo formatCurrency($ld['balance']); ?></span>
                        </div>
                        <span style="font-size: 0.65rem; background: <?php echo $late ? '#fef2f2' : '#fffbeb'; ?>; color: <?php echo $late ? '#b91c1c' : '#b45309'; ?>; padding: 2px 8px; border-radius: 40px; font-weight: 700; white-space: nowrap;">
                            <?php echo $late ? 'Overdue ' . abs($ld['days']) . ' days' : ($ld['days'] == 0 ? 'Due Today' : 'In ' . $ld['days'] . ' days'); ?>
                        </span>
                    </a>
                <?php endforeach; endif; ?>
                <?php if (count($landlordDues) > 6): ?>
                    <a href="modules/landlords/dues.php?period=next_30" style="font-size: 0.7rem; color: #4f46e5; font-weight: 700; text-decoration: none; text-align: center;">+<?php echo count($landlordDues) - 6; ?> more</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="table-box">
            <div class="box-header" style="display: flex; justify-content: space-between; align-items: center;">
                <h4><i class="fas fa-file-signature" style="color: #b45309;"></i> Landlord Agreements Expiring</h4>
                <a href="modules/landlords/expiry.php?period=next_3" style="font-size: 0.75rem; text-decoration: none; color: #4f46e5; font-weight: 700;">View all <i class="fas fa-arrow-right"></i></a>
            </div>
            <div style="display: flex; flex-direction: column; gap: 6px;">
                <?php if (empty($landlordExpiring)): ?>
                    <div style="font-size: 0.7rem; color: #94a3b8; background: #f8fafc; padding: 8px; border-radius: 8px;">No agreements expiring in the next 3 months.</div>
                <?php else: foreach (array_slice($landlordExpiring, 0, 7) as $le):
                    $gone = $le['days'] < 0; ?>
                    <a href="modules/landlords/view.php?id=<?php echo (int)$le['landlord_id']; ?>#agreements" style="text-decoration: none; display: flex; justify-content: space-between; align-items: center; background: #f8fafc; padding: 8px; border-radius: 8px;">
                        <div style="font-size: 0.7rem; color: #1e293b;">
                            <strong><?php echo htmlspecialchars($le['landlord_name']); ?></strong>
                            <span style="color: #64748b;">(<?php echo htmlspecialchars($le['site_code']); ?> · <?php echo htmlspecialchars($le['agreement_no']); ?>)</span>
                        </div>
                        <span style="font-size: 0.65rem; background: <?php echo $gone ? '#fef2f2' : '#fffbeb'; ?>; color: <?php echo $gone ? '#b91c1c' : '#b45309'; ?>; padding: 2px 8px; border-radius: 40px; font-weight: 700; white-space: nowrap;">
                            <?php echo $gone ? 'Expired ' . date('d M Y', strtotime($le['end_date'])) : ($le['days'] == 0 ? 'Expires Today' : 'Expires ' . date('d M Y', strtotime($le['end_date']))); ?>
                        </span>
                    </a>
                <?php endforeach; endif; ?>
                <?php if (count($landlordExpiring) > 7): ?>
                    <a href="modules/landlords/expiry.php?period=next_3" style="font-size: 0.7rem; color: #4f46e5; font-weight: 700; text-decoration: none; text-align: center;">+<?php echo count($landlordExpiring) - 7; ?> more</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Row 5: Footer Polished Row -->
    <div class="polished-footer" style="<?php 
        $footCols = 1; // Quick Links is always visible
        if ($canViewFinancials) $footCols += 2; // Top 10 Clients AND Top Proposals
        if (hasRole('admin')) $footCols++; // System Activity is admin only
        echo "grid-template-columns: repeat($footCols, 1fr);";
    ?>">
        <!-- Top 10 Clients -->
        <?php if ($canViewFinancials): ?>
        <div class="footer-card">
            <h5><i class="fas fa-medal" style="color: #ca8a04;"></i> Top 10 Clients</h5>
            <div style="max-height: 250px; overflow-y: auto; padding-right: 5px;">
                <?php
                 $topClients = $pdo->query("
                    SELECT p.name, SUM(b.grand_total) as total_spend 
                    FROM partners p 
                    JOIN bookings b ON p.id = b.client_id 
                    WHERE p.type='client' AND b.status != 'cancelled'
                    GROUP BY p.id, p.name 
                    ORDER BY total_spend DESC 
                    LIMIT 10
                 ")->fetchAll();
                 $rank = 1;
                foreach($topClients as $c): ?>
                <div class="client-mini" style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; border-bottom: 1px solid #f8fafc; padding-bottom: 6px;">
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 0.65rem; font-weight: 800; color: #94a3b8; width: 16px;">#<?php echo $rank++; ?></span>
                        <div class="c-icon" style="background: #e0f2fe; color: #0284c7; font-weight: 800; font-size: 0.75rem; width: 28px; height: 28px; border-radius: 6px; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                            <?php echo substr(htmlspecialchars(htmlspecialchars_decode($c['name'])),0,1); ?>
                        </div>
                        <span style="font-size: 0.75rem; font-weight: 700; color: #1e293b; max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="<?php echo htmlspecialchars(htmlspecialchars_decode($c['name']), ENT_QUOTES, 'UTF-8'); ?>">
                            <?php echo htmlspecialchars(htmlspecialchars_decode($c['name']), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </div>
                    <span style="font-size: 0.7rem; font-weight: 800; color: #10b981;"><?php echo formatCurrency($c['total_spend']); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Top Proposals -->
        <?php if ($canViewFinancials): ?>
        <div class="footer-card">
            <h5><i class="fas fa-crown" style="color: #ca8a04;"></i> Top Proposals</h5>
            <div class="client-list">
                <?php
                $topP = $pdo->query("
                    SELECT p.proposal_number, SUM(pi.amount) as rev, SUM((pi.sale_rate-pi.purchase_rate)*pi.days) as prof
                    FROM proposals p JOIN proposal_items pi ON p.id=pi.proposal_id
                    WHERE p.status != 'cancelled' GROUP BY p.id ORDER BY prof DESC LIMIT 4
                ")->fetchAll();
                foreach($topP as $tp): ?>
                <div class="client-mini">
                    <div class="c-icon" style="background: #eff6ff; color: #3b82f6;"><i class="fas fa-file-invoice"></i></div>
                    <div class="c-info">
                        <strong><?php echo $tp['proposal_number']; ?></strong>
                        <p style="color: #10b981; font-weight: 700; margin: 0; font-size: 0.7rem;">Profit: <?php echo formatCurrency($tp['prof']); ?></p>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <?php if (hasRole('admin')): ?>
        <div class="footer-card">
            <h5><i class="fas fa-history"></i> System Activity</h5>
            <div class="activity-list">
                <?php
                $activities = $pdo->query("SELECT a.*, u.username FROM activity_log a JOIN users u ON a.user_id = u.id ORDER BY a.id DESC LIMIT 4")->fetchAll();
                foreach($activities as $a): ?>
                <div class="a-mini">
                    <strong><?php echo $a['username']; ?></strong> <?php echo $a['action']; ?>
                    <span><?php echo date('d M h:i A', strtotime($a['created_at'])); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <div class="footer-card dark-card" style="background: #0f172a; color: white;">
            <h5 style="color: white;">Quick Links</h5>
            <div class="quick-links">
                <?php if (canAdd('proposals')): ?>
                <a href="modules/proposals/create.php"><i class="fas fa-plus"></i> New Proposal</a>
                <?php endif; ?>
                <?php if (canAdd('bookings')): ?>
                <a href="modules/operations/direct_booking.php"><i class="fas fa-plus-circle"></i> Direct Booking</a>
                <?php endif; ?>
                <?php if (canView('inventory')): ?>
                <a href="modules/inventory/sites.php"><i class="fas fa-th"></i> Inventory</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>



<script src="https://cdn.jsdelivr.net/npm/chart.js@4.6.1/dist/chart.umd.min.js"></script>
<script>
// Combined Chart (Billing vs Collections trends)
<?php if ($canViewFinancials): ?>
if (document.getElementById('cashflowChart')) {
    new Chart(document.getElementById('cashflowChart').getContext('2d'), {
        type: 'bar',
        data: {
            labels: <?php echo $chartMonths; ?>,
            datasets: [
                {
                    label: 'Total Billing',
                    data: <?php echo $chartBilling; ?>,
                    backgroundColor: 'rgba(99, 102, 241, 0.85)',
                    borderColor: '#6366f1',
                    borderWidth: 1,
                    borderRadius: 6,
                    barPercentage: 0.6
                },
                {
                    label: 'Total Collection',
                    data: <?php echo $chartCollection; ?>,
                    backgroundColor: 'rgba(16, 185, 129, 0.85)',
                    borderColor: '#10b981',
                    borderWidth: 1,
                    borderRadius: 6,
                    barPercentage: 0.6
                }
            ]
        },
        options: {
            maintainAspectRatio: false,
            responsive: true,
            plugins: {
                legend: {
                    position: 'top',
                    labels: { boxWidth: 12, font: { size: 10, weight: 'bold' } }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    grid: { color: '#f1f5f9' },
                    ticks: {
                        font: { size: 9 },
                        callback: function(value) { return '₹' + value.toLocaleString('en-IN'); }
                    }
                },
                x: {
                    grid: { display: false },
                    ticks: { font: { size: 9 } }
                }
            }
        }
    });
}
<?php endif; ?>

// Media Type Distribution (Doughnut)
<?php if ($canViewInventory): ?>
if (document.getElementById('typeChart')) {
    new Chart(document.getElementById('typeChart'), {
        type: 'doughnut',
        data: {
            labels: <?php echo $typeLabels; ?>,
            datasets: [{ 
                data: <?php echo $typeCounts; ?>, 
                backgroundColor: ['#6366f1', '#10b981', '#f59e0b', '#f43f5e', '#0d9488', '#8b5cf6'], 
                borderWidth: 0 
            }]
        },
        options: { 
            maintainAspectRatio: false, 
            cutout: '72%', 
            plugins: { 
                legend: { 
                    position: 'bottom', 
                    labels: { boxWidth: 8, font: { size: 9 } } 
                } 
            } 
        }
    });
}
<?php endif; ?>
</script>

<?php include_once __DIR__ . '/includes/footer.php'; ?>

