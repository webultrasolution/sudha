<?php
/**
 * Delete a non-GST Quotation bill (invoices.is_quotation = 1). Admin only.
 * The bill goes to trash (restorable), so it leaves the client ledger and outstanding at once.
 * Refused while any payment is linked to it. The booking becomes un-billed again and its totals
 * are re-synced (normal GST comes back), so a new tax invoice or quotation can be made from the popup.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/trash_helper.php';

header('Content-Type: application/json');
function dqOut(array $d) { echo json_encode($d); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') dqOut(['success' => false, 'message' => 'Use POST.']);
if (($_SESSION['user_role'] ?? '') !== 'admin') dqOut(['success' => false, 'message' => 'Only admin can delete a quotation.']);
if (!CsrfToken::validate()) dqOut(['success' => false, 'message' => 'Page expired. Refresh and try again.']);

$id = (int)($_POST['id'] ?? 0);
try {
    if (!$pdo->query("SHOW COLUMNS FROM invoices LIKE 'is_quotation'")->fetch()) dqOut(['success' => false, 'message' => 'Quotations are not enabled on this server.']);

    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT id, booking_id, invoice_number, is_quotation, type, total_amount FROM invoices WHERE id = ? FOR UPDATE");
    $st->execute([$id]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) { $pdo->rollBack(); dqOut(['success' => false, 'message' => 'Bill not found (maybe already deleted).']); }
    if ($inv['type'] !== 'tax' || (int)$inv['is_quotation'] !== 1) { $pdo->rollBack(); dqOut(['success' => false, 'message' => 'Only a Quotation can be deleted here, not a tax invoice.']); }

    // Money already received or waiting for approval against it: delete those payments first
    $st = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ? AND COALESCE(approval_status, 'approved') <> 'rejected'");
    $st->execute([$id]);
    [$payCount, $payTotal] = $st->fetch(PDO::FETCH_NUM);
    if ((int)$payCount > 0) {
        $pdo->rollBack();
        dqOut(['success' => false, 'message' => sprintf('%d payment(s) of Rs %s are linked to %s. Delete or move those payments first.', $payCount, number_format((float)$payTotal, 2), $inv['invoice_number'])]);
    }

    $userId = $_SESSION['user_id'] ?? null;
    $items = $pdo->prepare("SELECT id FROM invoice_items WHERE invoice_id = ?");
    $items->execute([$id]);
    foreach ($items->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
        move_row_to_trash($pdo, 'invoice_items', 'id', (int)$itemId, $userId, 'Quotation deleted - item moved to trash');
    }
    move_row_to_trash($pdo, 'invoices', 'id', $id, $userId, 'Quotation deleted from ledger');
    $pdo->prepare("DELETE FROM invoices WHERE id = ?")->execute([$id]); // in case the helper only copied it

    // A pending approval for this bill is no longer needed
    $pdo->prepare("UPDATE approval_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), remarks = CONCAT_WS(' | ', remarks, 'Quotation deleted by admin')
                   WHERE entity_type = 'invoice' AND entity_id = ? AND status = 'pending'")->execute([$userId, $id]);

    // Booking is un-billed again: recalculate its totals (normal GST, since there is no quotation now)
    if (!empty($inv['booking_id'])) syncBookingInvoiceFinancials($pdo, (int)$inv['booking_id']);

    logActivity('deleted quotation', 'financials', $id, "Quotation {$inv['invoice_number']} (Rs " . number_format((float)$inv['total_amount'], 2) . ") deleted; booking #{$inv['booking_id']} is un-billed again.");
    $pdo->commit();
    dqOut(['success' => true, 'message' => "Quotation {$inv['invoice_number']} deleted."]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('delete_quotation: ' . $e->getMessage());
    dqOut(['success' => false, 'message' => 'Could not delete the quotation. Please try again.']);
}
