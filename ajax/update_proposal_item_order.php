<?php
/**
 * Save the site order of one proposal.
 * POST JSON: { proposal_id (optional for old callers), item_ids: [proposal_items.id in the new order] }
 * Every id must belong to that proposal. Items of the proposal not in the list keep their
 * relative order and go after the listed ones, so sort_order never has gaps or clashes.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
    exit;
}
if (!canEdit('proposals')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'You do not have permission to edit proposals.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (!isset($data['item_ids']) || !is_array($data['item_ids']) || !$data['item_ids']) {
    echo json_encode(['success' => false, 'message' => 'Missing item IDs']);
    exit;
}

$ids = [];
foreach ($data['item_ids'] as $v) {
    $v = intval($v);
    if ($v > 0 && !in_array($v, $ids, true)) $ids[] = $v;
}
if (!$ids) {
    echo json_encode(['success' => false, 'message' => 'Missing item IDs']);
    exit;
}

try {
    $proposalId = intval($data['proposal_id'] ?? 0);
    if (!$proposalId) {
        // Older page versions send only item ids: take the proposal from the first item.
        $st = $pdo->prepare("SELECT proposal_id FROM proposal_items WHERE id = ?");
        $st->execute([$ids[0]]);
        $proposalId = intval($st->fetchColumn());
    }
    if (!$proposalId) {
        echo json_encode(['success' => false, 'message' => 'Proposal not found']);
        exit;
    }

    $st = $pdo->prepare("SELECT id FROM proposal_items WHERE proposal_id = ? ORDER BY sort_order ASC, id ASC");
    $st->execute([$proposalId]);
    $current = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    if ($foreign = array_diff($ids, $current)) {
        echo json_encode(['success' => false, 'message' => 'Some sites do not belong to this proposal. Reload the page and try again.']);
        exit;
    }
    $final = array_merge($ids, array_values(array_diff($current, $ids)));

    $pdo->beginTransaction();
    $up = $pdo->prepare("UPDATE proposal_items SET sort_order = ? WHERE id = ? AND proposal_id = ?");
    foreach ($final as $i => $id) $up->execute([$i + 1, $id, $proposalId]);
    $pdo->commit();
    echo json_encode(['success' => true, 'count' => count($final)]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('update_proposal_item_order: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not save the order. Please try again.']);
}
