<?php
/**
 * Financial year settings (admin only), JSON.
 *  GET  ?action=info  -> {current, saved_current, first, last, list, system, numbering:[{module_key, financial_year, prefix, next_value}]}
 *  POST action=save   (current: FY code or '' = follow today's date; add_next: 1 = open one more FY)  -> same as info
 * POST needs the CSRF token (header.php's fetch wrapper adds X-CSRF-Token). Logic: includes/fy_functions.php.
 * A new FY needs nothing copied: balances carry forward by themselves (opening = everything before 1 April) and every
 * document series starts again at 1 the first time a number is made in that FY.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/fy_functions.php';

header('Content-Type: application/json');
$out = function (array $d, int $code = 200) { http_response_code($code); echo json_encode($d); exit; };

if (($_SESSION['user_role'] ?? '') !== 'admin') $out(['success' => false, 'message' => 'Only admin can change financial year settings.'], 403);

$numbering = function () use ($pdo) {
    $fy = getFinancialYear();
    $st = $pdo->prepare("SELECT module_key, financial_year, prefix, next_value FROM document_sequences WHERE financial_year = ? ORDER BY module_key");
    $st->execute([$fy]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};

try {
    $action = $_REQUEST['action'] ?? 'info';
    if ($action === 'info') {
        $out(['success' => true] + fyAdminInfo() + ['numbering' => $numbering()]);
    }
    if ($action === 'save' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!CsrfToken::validate()) $out(['success' => false, 'message' => 'Page expired. Refresh and try again.'], 403);
        $in = [];
        if (isset($_POST['current'])) $in['current'] = $_POST['current'];
        if (!empty($_POST['add_next'])) $in['add_next'] = true;
        $info = fySaveSettings($pdo, $in);
        $out(['success' => true, 'message' => 'Financial year settings saved.'] + $info + ['numbering' => $numbering()]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()], 422);
}
