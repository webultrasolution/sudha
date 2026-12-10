<?php
/**
 * Godown flex stock API (JSON). GET = read, POST = write (CSRF header X-CSRF-Token, added by header.php's fetch/xhr wrapper).
 * Logic: includes/flex_stock_functions.php. UI contract: docs/GODOWN_FLEX_ANTIGRAVITY_PROMPT.md.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/flex_stock_functions.php';

$action = $_REQUEST['action'] ?? '';

function flexOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

try {
    flexEnsureSchema($pdo);
    if (!flexCan('view')) flexOut(['success' => false, 'message' => 'You do not have access to Godown Flex Stock.'], 403);

    if (in_array($action, ['stock_in', 'stock_out', 'delete'], true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') flexOut(['success' => false, 'message' => 'Use POST.'], 405);
        if (!CsrfToken::validate()) flexOut(['success' => false, 'message' => 'Page expired. Refresh and try again.', 'error' => 'csrf_token_invalid'], 403);
    }

    switch ($action) {
        case 'meta':
            flexOut(['success' => true] + flexMeta($pdo));
        case 'list':
            flexOut(['success' => true] + flexList($pdo, $_GET));
        case 'stock':
            flexOut(['success' => true] + flexStock($pdo, $_GET));
        case 'report':
            flexOut(['success' => true] + flexReport($pdo, $_GET));
        case 'booking_search':
            flexOut(['success' => true, 'bookings' => flexBookingSearch($pdo, trim((string)($_GET['q'] ?? '')))]);
        case 'export':
            // CSV of the register for the current filters
            $res = flexList($pdo, ['per_page' => 500, 'page' => 1] + $_GET);
            $rows = $res['rows'];
            for ($pg = 2; count($rows) < $res['total'] && $pg <= 40; $pg++) {
                $rows = array_merge($rows, flexList($pdo, ['per_page' => 500, 'page' => $pg] + $_GET)['rows']);
            }
            $cell = function ($v) {
                $v = (string)$v;
                if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v; // stop spreadsheet formulas
                return $v;
            };
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="godown_flex_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'In/Out', 'Length (ft)', 'Width (ft)', 'Flex', 'Sq.ft each', 'Total sq.ft', 'Campaign', 'Display', 'Booking', 'Client', 'Reason', 'Site', 'Handled by', 'Entered by', 'Remarks']);
            foreach ($rows as $r) {
                fputcsv($out, array_map($cell, [date('d-m-Y', strtotime($r['entry_date'])), strtoupper($r['entry_type']), $r['length_ft'], $r['width_ft'], $r['pieces'],
                    $r['sqft_each'], $r['total_sqft'], $r['campaign'], $r['display_name'], $r['booking_number'], $r['client_name'], $r['reason_label'], $r['site_name'],
                    $r['handled_by_name'], $r['created_by_name'], $r['remarks']]));
            }
            fclose($out);
            exit;
        case 'stock_in':
            flexOut(['success' => true, 'message' => 'Stock in saved.'] + flexStockIn($pdo, $_POST));
        case 'stock_out':
            flexOut(['success' => true, 'message' => 'Stock out saved.'] + flexStockOut($pdo, $_POST));
        case 'delete':
            flexDelete($pdo, (int)($_POST['id'] ?? 0));
            flexOut(['success' => true, 'message' => 'Entry deleted.']);
    }
    flexOut(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (FlexError $e) {
    flexOut(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('flex_stock.php: ' . $e->getMessage());
    flexOut(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
