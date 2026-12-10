<?php
/**
 * Client receipt against several tax invoices at once (same date, mode and reference).
 * One payments row is recorded per invoice, exactly like a single receipt from the ledger.
 *
 * POST JSON:
 *   partner_id, payment_date (Y-m-d), payment_mode, reference_no, notes,
 *   bills: [{invoice_id, amount}, ...],
 *   confirm_duplicate (optional, 1 = save even if the same receipt already exists)
 * Response:
 *   {success: true, payment_ids: [...], count, total, message}
 *   {success: false, message}                                   validation error, nothing saved
 *   {success: false, duplicate: true, duplicates: [...], message} same invoice + date + amount already recorded;
 *       resend with confirm_duplicate = 1 to save anyway
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';

header('Content-Type: application/json');

function bulkReceiptFail($message, array $extra = []) {
    echo json_encode(['success' => false, 'message' => $message] + $extra);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') bulkReceiptFail('Method not allowed.');
if (!canAdd('financials')) bulkReceiptFail('Access Denied: You do not have permission to record payments.');

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) $data = $_POST;

$partnerId = intval($data['partner_id'] ?? 0);
$paymentDate = trim((string)($data['payment_date'] ?? ''));
$paymentMode = clean($data['payment_mode'] ?? 'NEFT');
$referenceNo = clean($data['reference_no'] ?? '');
$generalNotes = clean($data['notes'] ?? '');
$confirmDuplicate = !empty($data['confirm_duplicate']);
$bills = is_array($data['bills'] ?? null) ? $data['bills'] : [];

$stmt = $pdo->prepare("SELECT id, name FROM partners WHERE id = ? AND type = 'client'");
$stmt->execute([$partnerId]);
$client = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$client) bulkReceiptFail('Client not found.');

$d = DateTime::createFromFormat('Y-m-d', $paymentDate);
if (!$d || $d->format('Y-m-d') !== $paymentDate) bulkReceiptFail('Please enter a valid receipt date.');
if ($paymentDate > date('Y-m-d')) bulkReceiptFail('Receipt date cannot be in the future.');

// Clean the bill list: positive amounts, each invoice once
$lines = [];
foreach ($bills as $b) {
    $invId = intval($b['invoice_id'] ?? 0);
    $amt = round(floatval($b['amount'] ?? 0), 2);
    if ($invId <= 0 || $amt <= 0) continue;
    if (isset($lines[$invId])) bulkReceiptFail('The same invoice is selected twice. Please select each invoice once.');
    $lines[$invId] = $amt;
}
if (!$lines) bulkReceiptFail('Please select at least one invoice and enter the amount received.');

// Every invoice must be an approved tax invoice of this client. Outstanding counts approved and
// pending-approval receipts, so a receipt waiting for approval cannot be entered a second time.
$ids = array_keys($lines);
$in = implode(',', array_fill(0, count($ids), '?'));
$stmt = $pdo->prepare("
    SELECT i.id, i.invoice_number, i.total_amount, i.entity_id,
           COALESCE((SELECT SUM(p.amount) FROM payments p
                     WHERE p.invoice_id = i.id AND p.type = 'receivable'
                       AND (p.approval_status IN ('approved', 'pending_approval') OR p.approval_status IS NULL)), 0) AS received
    FROM invoices i JOIN bookings b ON b.id = i.booking_id
    WHERE i.id IN ($in) AND b.client_id = ? AND i.approval_status = 'approved'");
$stmt->execute(array_merge($ids, [$partnerId]));
$invoices = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $invoices[$r['id']] = $r;

$errors = [];
foreach ($lines as $invId => $amt) {
    if (!isset($invoices[$invId])) { $errors[] = "Invoice #$invId is not an approved invoice of this client."; continue; }
    $inv = $invoices[$invId];
    $outstanding = round((float)$inv['total_amount'] - (float)$inv['received'], 2);
    if ($amt > $outstanding + 0.01) {
        $errors[] = $inv['invoice_number'] . ': amount ' . formatCurrency($amt) . ' is more than the balance ' . formatCurrency(max(0, $outstanding)) . '.';
    }
}
if ($errors) bulkReceiptFail(implode("\n", $errors));

// Same invoice, same date, same amount already recorded? Ask before saving it again.
if (!$confirmDuplicate) {
    $dup = $pdo->prepare("SELECT p.id, p.amount, p.payment_date, p.transaction_id, p.approval_status FROM payments p
                          WHERE p.invoice_id = ? AND p.type = 'receivable' AND p.payment_date = ? AND ABS(p.amount - ?) < 0.01
                            AND (p.approval_status IS NULL OR p.approval_status <> 'rejected')");
    $duplicates = [];
    foreach ($lines as $invId => $amt) {
        $dup->execute([$invId, $paymentDate, $amt]);
        foreach ($dup->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $duplicates[] = ['invoice_id' => $invId, 'invoice_number' => $invoices[$invId]['invoice_number']] + $r;
        }
    }
    if ($duplicates) {
        bulkReceiptFail('A receipt with the same invoice, date and amount is already recorded. Save it again?', ['duplicate' => true, 'duplicates' => $duplicates]);
    }
}

$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
$approvalStatus = $isAdmin ? 'approved' : 'pending_approval';
$userId = $_SESSION['user_id'] ?? 0;

try {
    $pdo->beginTransaction();
    $ins = $pdo->prepare("INSERT INTO payments (partner_id, entity_id, amount, payment_date, payment_mode, transaction_id, type, invoice_id, proposal_id, notes, approval_status)
                          VALUES (?, ?, ?, ?, ?, ?, 'receivable', ?, NULL, ?, ?)");
    $ar = $pdo->prepare("INSERT INTO approval_requests (entity_type, entity_id, entity_ref, requested_by, status) VALUES ('payment', ?, ?, ?, 'pending')");
    $paymentIds = [];
    $total = 0.0;
    foreach ($lines as $invId => $amt) {
        $inv = $invoices[$invId];
        $entityId = $inv['entity_id'] ?: ($_SESSION['active_entity_id'] ?? null);
        $note = 'Against Inv ' . $inv['invoice_number'] . ($generalNotes !== '' ? ' (' . $generalNotes . ')' : '');
        $ins->execute([$partnerId, $entityId, $amt, $paymentDate, $paymentMode, $referenceNo, $invId, $note, $approvalStatus]);
        $paymentId = (int)$pdo->lastInsertId();
        $paymentIds[] = $paymentId;
        $total += $amt;
        if ($isAdmin) {
            updateDocumentPaymentStatus($pdo, $invId, null);
        } else {
            $ar->execute([$paymentId, "Cust Pmt #$paymentId (" . $inv['invoice_number'] . ")", $userId]);
        }
    }
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('save_bulk_receipt: ' . $e->getMessage());
    bulkReceiptFail('Could not save the receipt. Nothing was recorded. Please try again.');
}

echo json_encode([
    'success' => true,
    'payment_ids' => $paymentIds,
    'count' => count($paymentIds),
    'total' => round($total, 2),
    'message' => count($paymentIds) . ' invoice' . (count($paymentIds) == 1 ? '' : 's') . ' marked received (' . formatCurrency($total) . ')'
               . ($isAdmin ? '.' : ', sent for approval.'),
]);
