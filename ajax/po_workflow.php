<?php
/**
 * Purchase order correct-and-resubmit / admin delete (JSON). Rules: includes/po_workflow_functions.php.
 * POST needs the CSRF token (header.php's fetch wrapper adds X-CSRF-Token).
 *  GET  action=get&id=                -> {po, items[], can_rectify, rectify_block, can_delete, delete_block}
 *  POST action=rectify (JSON body or form): id, items=[{id, start_date, end_date, cost}], remarks?, note?
 *                                     -> {po_number, revision, po_amount, total_amount, changes[]}
 *  POST action=delete  id             -> admin only; PO moves to Trash
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/po_workflow_functions.php';

$out = function (array $d, int $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d); exit; };
if (!poWfIsAdmin() && !canView('financials')) $out(['success' => false, 'message' => 'You do not have access to purchase orders.'], 403);

$in = $_POST;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
}
$action = $_GET['action'] ?? ($in['action'] ?? '');
$id = (int)($_GET['id'] ?? ($in['id'] ?? 0));

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !CsrfToken::validate()) $out(['success' => false, 'message' => 'Page expired. Refresh and try again.'], 403);
    if (!$id) $out(['success' => false, 'message' => 'PO id is required.'], 422);
    switch ($action) {
        case 'get':
            $out(['success' => true] + poWfGet($pdo, $id));
        case 'rectify':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['success' => false, 'message' => 'Use POST.'], 405);
            $items = $in['items'] ?? [];
            if (is_string($items)) $items = json_decode($items, true) ?: [];
            $r = poWfRectify($pdo, $id, is_array($items) ? $items : [], array_key_exists('remarks', $in) ? (string)$in['remarks'] : null, (string)($in['note'] ?? ''));
            $out(['success' => true, 'message' => "PO {$r['po_number']} sent to admin for approval again (revision {$r['revision']})."] + $r);
        case 'delete':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['success' => false, 'message' => 'Use POST.'], 405);
            if (!poWfIsAdmin()) $out(['success' => false, 'message' => 'Only admin can delete a purchase order.'], 403);
            $no = poWfDelete($pdo, $id);
            $out(['success' => true, 'message' => "PO $no deleted. It can be restored from Admin > Trash."]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()], 422);
}
