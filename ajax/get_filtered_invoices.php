<?php
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/fy_functions.php';
if (session_status() === PHP_SESSION_NONE) session_start();

header('Content-Type: application/json');

if (!canView('financials')) {
    echo json_encode(['success' => false, 'message' => 'Access Denied']);
    exit;
}

$listFy = fyRange();

$clientFilter = isset($_GET['client_id']) ? intval($_GET['client_id']) : 0;
$campaignFilter = trim($_GET['campaign_name'] ?? '');
$periodFilter = $_GET['period'] ?? '';
$fromDate = $_GET['from_date'] ?? '';
$toDate = $_GET['to_date'] ?? '';
if ($periodFilter === '' && $fromDate === '' && $toDate === '') {
    $periodFilter = 'this_year';
} elseif ($periodFilter === '' && ($fromDate !== '' || $toDate !== '')) {
    $periodFilter = 'custom';
}

$where = 'WHERE 1=1 AND i.approval_status != \'rejected\'';
$params = [];

$activeEntityId = $_SESSION['active_entity_id'] ?? null;
if ($activeEntityId) {
    $where .= ' AND i.entity_id = ?';
    $params[] = $activeEntityId;
}

if ($clientFilter) {
    $where .= ' AND b.client_id = ?';
    $params[] = $clientFilter;
}
if ($campaignFilter !== '') {
    $where .= ' AND b.campaign_name LIKE ?';
    $params[] = '%' . $campaignFilter . '%';
}

$periodStart = null;
$periodEnd = null;

if ($periodFilter === 'today') {
    $periodStart = date('Y-m-d');
    $periodEnd = date('Y-m-d');
} elseif ($periodFilter === 'this_month') {
    $periodStart = date('Y-m-01');
    $periodEnd = date('Y-m-t');
} elseif ($periodFilter === 'last_month') {
    $periodStart = date('Y-m-01', strtotime('last month'));
    $periodEnd = date('Y-m-t', strtotime('last month'));
} elseif ($periodFilter === 'this_quarter') {
    $current_month = date('m');
    $current_year = date('Y');
    if ($current_month >= 1 && $current_month <= 3) {
        $periodStart = "$current_year-01-01"; $periodEnd = "$current_year-03-31";
    } elseif ($current_month >= 4 && $current_month <= 6) {
        $periodStart = "$current_year-04-01"; $periodEnd = "$current_year-06-30";
    } elseif ($current_month >= 7 && $current_month <= 9) {
        $periodStart = "$current_year-07-01"; $periodEnd = "$current_year-09-30";
    } else {
        $periodStart = "$current_year-10-01"; $periodEnd = "$current_year-12-31";
    }
} elseif ($periodFilter === 'last_quarter') {
    $current_month = date('m');
    $current_year = date('Y');
    if ($current_month >= 1 && $current_month <= 3) {
        $last_year = $current_year - 1;
        $periodStart = "$last_year-10-01"; $periodEnd = "$last_year-12-31";
    } elseif ($current_month >= 4 && $current_month <= 6) {
        $periodStart = "$current_year-01-01"; $periodEnd = "$current_year-03-31";
    } elseif ($current_month >= 7 && $current_month <= 9) {
        $periodStart = "$current_year-04-01"; $periodEnd = "$current_year-06-30";
    } else {
        $periodStart = "$current_year-07-01"; $periodEnd = "$current_year-09-30";
    }
} elseif ($periodFilter === 'this_year') {
    $periodStart = $listFy['from'];
    $periodEnd = $listFy['to'];
} elseif ($periodFilter === 'all') {
    $periodStart = null;
    $periodEnd = null;
} elseif ($periodFilter === 'custom' && !empty($fromDate) && !empty($toDate)) {
    $periodStart = $fromDate;
    $periodEnd = $toDate;
}

if ($periodStart && $periodEnd) {
    $where .= " AND COALESCE(i.invoice_date, DATE(i.created_at)) >= ? AND COALESCE(i.invoice_date, DATE(i.created_at)) <= ?";
    $params[] = $periodStart;
    $params[] = $periodEnd;
}

$stmt = $pdo->prepare("
    SELECT i.id, i.invoice_number, i.booking_id, i.type
    FROM invoices i
    JOIN bookings b ON i.booking_id = b.id
    $where
    ORDER BY i.id DESC
");
$stmt->execute($params);
$invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode(['success' => true, 'invoices' => $invoices]);
exit;
