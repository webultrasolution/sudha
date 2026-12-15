<?php
/**
 * Purchase order approval loop and admin-only delete.
 *   draft / pending_approval --(admin approves)--> approved
 *   pending_approval --(admin rejects, reason required)--> rejected (status stays 'draft', never 'cancelled')
 *   rejected --(creator / user with Financials edit corrects period & amounts and resubmits)--> pending_approval
 *     (revision_count + 1, a fresh approval request goes to admin's Approvals queue)
 *   delete: admin only, moves the PO with its lines and attachments to Trash (restorable from Admin > Trash);
 *     refused once the vendor invoice is approved or the PO is paid.
 * Used by ajax/po_workflow.php, ajax/approve_entity.php and modules/financials/purchase_orders.php.
 */
include_once __DIR__ . '/trash_helper.php';

function poWfEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    // DDL commits an open transaction, so only run it when the column is really missing
    if (!$pdo->query("SHOW COLUMNS FROM purchase_orders LIKE 'revision_count'")->fetch()) {
        $pdo->exec("ALTER TABLE purchase_orders ADD COLUMN revision_count INT NOT NULL DEFAULT 0");
    }
    $done = true;
}

function poWfIsAdmin(): bool {
    return ($_SESSION['user_role'] ?? '') === 'admin';
}

function poWfLoad(PDO $pdo, int $id): array {
    poWfEnsureSchema($pdo);
    $st = $pdo->prepare("SELECT po.*, v.name AS vendor_name, v.gstin AS vendor_gstin, u.name AS created_by_name
                         FROM purchase_orders po LEFT JOIN partners v ON v.id = po.vendor_id LEFT JOIN users u ON u.id = po.created_by
                         WHERE po.id = ?");
    $st->execute([$id]);
    $po = $st->fetch(PDO::FETCH_ASSOC);
    if (!$po) throw new Exception('Purchase order not found.');
    return $po;
}

/** Can the current user correct and resubmit this PO? Returns '' when yes, else the reason why not. */
function poWfRectifyBlock(array $po): string {
    if (!in_array($po['approval_status'], ['rejected', 'draft'], true)) return 'Only a rejected PO can be corrected and resubmitted.';
    if (isPoCostLocked($po)) return 'The vendor invoice of this PO is already approved.';
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if (!poWfIsAdmin() && $uid !== (int)$po['created_by'] && !canEdit('financials')) return 'Only the person who made this PO, accounts or admin can correct it.';
    return '';
}

/** Why the current user may not delete this PO ('' = may delete). */
function poWfDeleteBlock(array $po): string {
    if (!poWfIsAdmin()) return 'Only admin can delete a purchase order.';
    if (isPoCostLocked($po)) return 'The vendor invoice of this PO is approved. It cannot be deleted.';
    if ($po['status'] === 'paid') return 'This PO is paid. It cannot be deleted.';
    return '';
}

/** PO with its lines, for the correct-and-resubmit form. */
function poWfGet(PDO $pdo, int $id): array {
    $po = poWfLoad($pdo, $id);
    $st = $pdo->prepare("SELECT pi.id, pi.site_id, s.site_code, s.name AS site_name, pi.description, pi.start_date, pi.end_date, pi.days, pi.monthly_rate, pi.cost
                         FROM po_items pi LEFT JOIN sites s ON s.id = pi.site_id WHERE pi.po_id = ? ORDER BY pi.id");
    $st->execute([$id]);
    $rectify = poWfRectifyBlock($po);
    $delete = poWfDeleteBlock($po);
    return [
        'po' => ['id' => (int)$po['id'], 'po_number' => $po['po_number'], 'type' => $po['type'], 'po_date' => $po['po_date'], 'status' => $po['status'],
                 'approval_status' => $po['approval_status'], 'rejection_reason' => $po['rejection_reason'], 'revision_count' => (int)$po['revision_count'],
                 'vendor_name' => $po['vendor_name'], 'vendor_gstin' => $po['vendor_gstin'], 'remarks' => $po['remarks'], 'created_by_name' => $po['created_by_name'],
                 'po_amount' => (float)$po['po_amount'], 'cgst_amount' => (float)$po['cgst_amount'], 'sgst_amount' => (float)$po['sgst_amount'],
                 'igst_amount' => (float)$po['igst_amount'], 'total_amount' => (float)$po['total_amount']],
        'items' => array_map(fn($i) => $i + ['cost' => (float)$i['cost']], $st->fetchAll(PDO::FETCH_ASSOC)),
        'can_rectify' => $rectify === '', 'rectify_block' => $rectify,
        'can_delete' => $delete === '', 'delete_block' => $delete,
    ];
}

/** Put the PO back in admin's approval queue. */
function poWfQueue(PDO $pdo, array $po): void {
    $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'purchase_order' AND entity_id = ? AND status = 'pending'")->execute([$po['id']]);
    $pdo->prepare("INSERT INTO approval_requests (entity_type, entity_id, entity_ref, requested_by, status) VALUES ('purchase_order', ?, ?, ?, 'pending')")
        ->execute([$po['id'], $po['po_number'], (int)($_SESSION['user_id'] ?? 0)]);
}

/**
 * Correct a rejected PO and send it for approval again.
 * $items: [{id, start_date 'Y-m-d', end_date 'Y-m-d', cost}] for lines of this PO (lines not sent stay as they are).
 * Totals are recalculated; GST keeps the PO's pattern (IGST 18% / CGST+SGST 9% each / none).
 */
function poWfRectify(PDO $pdo, int $id, array $items, ?string $remarks, string $note = ''): array {
    $po = poWfLoad($pdo, $id);
    if ($b = poWfRectifyBlock($po)) throw new Exception($b);
    $st = $pdo->prepare("SELECT * FROM po_items WHERE po_id = ?");
    $st->execute([$id]);
    $lines = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) $lines[(int)$l['id']] = $l;

    $changes = [];
    $upd = [];
    foreach ($items as $it) {
        $lid = (int)($it['id'] ?? 0);
        if (!isset($lines[$lid])) throw new Exception('A line does not belong to this PO.');
        $old = $lines[$lid];
        $s = (string)($it['start_date'] ?? $old['start_date']);
        $e = (string)($it['end_date'] ?? $old['end_date']);
        $c = round((float)($it['cost'] ?? $old['cost']), 2);
        foreach ([$s, $e] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) throw new Exception('Enter valid dates.');
        }
        if ($e < $s) throw new Exception('End date cannot be before start date.');
        if ($c <= 0) throw new Exception('Amount must be more than 0.');
        $days = (int)((strtotime($e) - strtotime($s)) / 86400) + 1;
        if ($s !== (string)$old['start_date'] || $e !== (string)$old['end_date']) $changes[] = "line $lid period {$old['start_date']}..{$old['end_date']} -> $s..$e";
        if (abs($c - (float)$old['cost']) > 0.004) $changes[] = "line $lid amount " . number_format((float)$old['cost'], 2, '.', '') . " -> " . number_format($c, 2, '.', '');
        // monthly_rate follows the amount when it was the same as the amount (single-period lines)
        $rate = abs((float)$old['monthly_rate'] - (float)$old['cost']) < 0.01 ? $c : (float)$old['monthly_rate'];
        $upd[$lid] = [$s, $e, $days, $rate, $c];
        $lines[$lid]['cost'] = $c;
    }

    $base = round(array_sum(array_map(fn($l) => (float)$l['cost'], $lines)), 2);
    $igst = $cgst = $sgst = 0.0;
    if ((float)$po['igst_amount'] > 0) $igst = round($base * 0.18, 2);
    elseif ((float)$po['cgst_amount'] > 0 || ((float)$po['po_amount'] <= 0 && vendorHasGST(trim((string)$po['vendor_gstin'])))) { $cgst = round($base * 0.09, 2); $sgst = $cgst; }
    $total = round($base + $igst + $cgst + $sgst, 2);
    $remarks = $remarks === null ? $po['remarks'] : mb_substr(trim(strip_tags($remarks)), 0, 255);

    $pdo->beginTransaction();
    try {
        $u = $pdo->prepare("UPDATE po_items SET start_date = ?, end_date = ?, days = ?, monthly_rate = ?, cost = ? WHERE id = ? AND po_id = ?");
        foreach ($upd as $lid => [$s, $e, $days, $rate, $c]) $u->execute([$s, $e, $days, $rate, $c, $lid, $id]);
        $pdo->prepare("UPDATE purchase_orders SET po_amount = ?, cgst_amount = ?, sgst_amount = ?, igst_amount = ?, total_amount = ?, remarks = ?,
                              approval_status = 'pending_approval', status = 'draft', rejection_reason = NULL, approved_by = NULL, approved_at = NULL,
                              revision_count = revision_count + 1 WHERE id = ?")
            ->execute([$base, $cgst, $sgst, $igst, $total, $remarks, $id]);
        poWfQueue($pdo, $po);
        $pdo->commit();
    } catch (Exception $ex) { $pdo->rollBack(); throw $ex; }

    $rev = (int)$po['revision_count'] + 1;
    $desc = "PO {$po['po_number']} corrected and resubmitted (revision $rev). Rejected for: " . ($po['rejection_reason'] ?: '-')
          . ($changes ? '. Changes: ' . implode('; ', $changes) : '. No change in lines')
          . ($note !== '' ? '. Note: ' . mb_substr(trim(strip_tags($note)), 0, 300) : '');
    logActivity('resubmitted PO for approval', 'financials', $id, $desc);
    return ['po_number' => $po['po_number'], 'revision' => $rev, 'po_amount' => $base, 'total_amount' => $total, 'changes' => $changes];
}

/** Admin rejects a PO: reason required; the PO stays editable (status draft) so it can be corrected and resubmitted. */
function poWfReject(PDO $pdo, int $id, string $reason, int $adminId): string {
    $reason = trim(strip_tags($reason));
    if (mb_strlen($reason) < 3) throw new Exception('Write the reason for rejecting this PO, so it can be corrected.');
    $st = $pdo->prepare("SELECT po_number FROM purchase_orders WHERE id = ?");
    $st->execute([$id]);
    $poNo = $st->fetchColumn();
    if ($poNo === false) throw new Exception('Purchase order not found.');
    $pdo->prepare("UPDATE purchase_orders SET approval_status = 'rejected', status = 'draft', approved_by = ?, approved_at = NOW(), rejection_reason = ? WHERE id = ?")
        ->execute([$adminId, mb_substr($reason, 0, 1000), $id]);
    return (string)$poNo;
}

/** Admin deletes a PO: lines, attachments and the PO go to Trash (restorable). */
function poWfDelete(PDO $pdo, int $id): string {
    $po = poWfLoad($pdo, $id);
    if ($b = poWfDeleteBlock($po)) throw new Exception($b);
    $uid = $_SESSION['user_id'] ?? null;
    ensure_trash_table($pdo); // may create the table (DDL), so before the transaction
    $pdo->beginTransaction();
    try {
        foreach (['po_items', 'po_attachments'] as $t) {
            $st = $pdo->prepare("SELECT id FROM $t WHERE po_id = ?");
            $st->execute([$id]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rid) move_row_to_trash($pdo, $t, 'id', $rid, $uid, "PO {$po['po_number']} deleted");
        }
        $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'purchase_order' AND entity_id = ? AND status = 'pending'")->execute([$id]);
        if (!move_row_to_trash($pdo, 'purchase_orders', 'id', $id, $uid, "Purchase order {$po['po_number']} deleted by admin")) throw new Exception('Could not move the PO to Trash.');
        $pdo->commit();
    } catch (Exception $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    logActivity('deleted PO', 'financials', $id, "Purchase Order {$po['po_number']} deleted by admin (moved to Trash).");
    return (string)$po['po_number'];
}
