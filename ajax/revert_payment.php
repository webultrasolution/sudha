<?php
/**
 * Admin reverts a recorded payment / receipt (JSON).
 * POST id, reason (required). The payment row moves to Trash (Admin > Trash can restore it), so its entry
 * disappears from the ledger; the invoice / PO payment status is recalculated; a pending approval request for
 * it is removed; the reason is written to the activity log.
 * Non-admin -> 403. CSRF token required (header.php's fetch wrapper adds X-CSRF-Token).
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/trash_helper.php';

header('Content-Type: application/json');
$fail = function ($msg, $code = 422) { http_response_code($code); echo json_encode(['success' => false, 'message' => $msg]); exit; };

if ($_SERVER['REQUEST_METHOD'] !== 'POST') $fail('Use POST.', 405);
if (($_SESSION['user_role'] ?? '') !== 'admin') $fail('Only admin can revert a payment.', 403);
if (!CsrfToken::validate()) $fail('Page expired. Refresh and try again.', 403);

$id = (int)($_POST['id'] ?? 0);
$reason = trim(strip_tags((string)($_POST['reason'] ?? '')));
if ($id <= 0) $fail('Payment id is required.');
if (mb_strlen($reason) < 3) $fail('Write the reason for reverting this payment.');

$st = $pdo->prepare("SELECT p.*, pr.name AS partner_name, i.invoice_number FROM payments p
                     LEFT JOIN partners pr ON pr.id = p.partner_id LEFT JOIN invoices i ON i.id = p.invoice_id WHERE p.id = ?");
$st->execute([$id]);
$pay = $st->fetch(PDO::FETCH_ASSOC);
if (!$pay) $fail('Payment not found. It may already be reverted.', 404);

$label = ($pay['type'] === 'receivable' ? 'Receipt' : 'Payment') . " #$id of " . formatCurrency($pay['amount'])
       . ' dated ' . date('d M Y', strtotime($pay['payment_date']))
       . ($pay['partner_name'] ? ' (' . $pay['partner_name'] . ')' : '')
       . ($pay['invoice_number'] ? ' against ' . $pay['invoice_number'] : '')
       . ($pay['transaction_id'] ? ', ref ' . $pay['transaction_id'] : '');

try {
    ensure_trash_table($pdo); // may create the table (DDL), so before the transaction
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'payment' AND entity_id = ? AND status = 'pending'")->execute([$id]);
    if (!move_row_to_trash($pdo, 'payments', 'id', $id, $_SESSION['user_id'] ?? null, mb_substr("Reverted by admin: $reason", 0, 255))) {
        throw new Exception('Could not move the payment to Trash.');
    }
    updateDocumentPaymentStatus($pdo, $pay['invoice_id'], $pay['proposal_id']);
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('revert_payment: ' . $e->getMessage());
    $fail('Could not revert the payment. Nothing was changed.', 500);
}

logActivity('reverted payment', 'financials', $id, "$label reverted. Reason: " . mb_substr($reason, 0, 500));
echo json_encode(['success' => true, 'message' => "$label reverted. It can be restored from Admin > Trash."]);
