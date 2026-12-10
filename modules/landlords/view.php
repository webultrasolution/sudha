<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
include_once __DIR__ . '/../../includes/csrf.php';
include_once __DIR__ . '/../../includes/landlord_functions.php';
include_once __DIR__ . '/../../includes/fy_functions.php';

checkAuth();
requirePermission('landlords', 'view');
if (!landlordTablesReady($pdo)) { header('Location: index.php'); exit; }

$id = intval($_GET['id'] ?? $_POST['landlord_id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
$stmt->execute([$id]);
$landlord = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$landlord) { header('Location: index.php?error=' . urlencode('Landlord not found.')); exit; }

$isAdmin = hasRole('admin');
$back = fn($msg, $anchor = '') => header('Location: view.php?id=' . $id . '&' . $msg . ($anchor ? '#' . $anchor : ''));

/** Due of THIS landlord (never act on another landlord's rows). */
function llDueForLandlord($pdo, $dueId, $landlordId) {
    $stmt = $pdo->prepare("SELECT d.*, a.landlord_id, a.site_id, a.entity_id, a.agreement_no FROM landlord_dues d
                           JOIN landlord_agreements a ON a.id = d.agreement_id WHERE d.id = ? AND a.landlord_id = ?");
    $stmt->execute([$dueId, $landlordId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    CsrfToken::validateOrDie();
    $action = $_POST['action'];
    $uid = $_SESSION['user_id'] ?? null;

    try {
        if ($action === 'record_payment') {
            requirePermission('landlords', 'add');
            $due = llDueForLandlord($pdo, intval($_POST['due_id'] ?? 0), $id);
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            $date = ll_date($_POST['payment_date'] ?? '');
            if (!$due) throw new Exception('Rent due not found.');
            if (in_array($due['status'], ['paid', 'waived'], true)) throw new Exception('This due is already settled.');
            $balance = round($due['amount'] - $due['paid_amount'], 2);
            if ($amount <= 0) throw new Exception('Enter the amount paid.');
            if ($amount > $balance + 0.01) throw new Exception('Amount is more than the balance of ' . ll_money($balance) . '.');
            if (!$date) throw new Exception('Enter the payment date.');
            if ($date > date('Y-m-d')) throw new Exception('Payment date cannot be in the future.');
            $receipt = landlordStoreUpload($_FILES['receipt_file'] ?? null);
            $status = $isAdmin ? 'approved' : 'pending_approval';

            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO landlord_payments (landlord_id, agreement_id, due_id, entity_id, payment_date, gross_amount, tds_amount, net_amount,
                           payment_mode, reference_no, receipt_file, notes, approval_status, approved_by, approved_at, created_by)
                           VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $due['agreement_id'], $due['id'], $due['entity_id'], $date, $amount, $amount,
                           ll_str($_POST['payment_mode'] ?? '', 30), ll_str($_POST['reference_no'] ?? '', 100), $receipt,
                           ll_str($_POST['notes'] ?? ''), $status, $isAdmin ? $uid : null, $isAdmin ? date('Y-m-d H:i:s') : null, $uid]);
            $payId = $pdo->lastInsertId();
            recalcLandlordDue($pdo, $due['id']);
            $pdo->commit();
            logActivity('create', 'landlord_payment', $payId, 'Rent payment ' . ll_money($amount) . ' to ' . $landlord['name'] . ' (' . $due['agreement_no'] . ')');
            $back($isAdmin ? 'msg=paid' : 'msg=paid_pending', 'payments');
        }

        elseif ($action === 'edit_due_amount') {
            requirePermission('landlords', 'edit');
            $due = llDueForLandlord($pdo, intval($_POST['due_id'] ?? 0), $id);
            $amount = round((float)($_POST['amount'] ?? 0), 2);
            if (!$due) throw new Exception('Rent due not found.');
            if ($due['status'] === 'waived') throw new Exception('Un-waive this due before changing its amount.');
            if ($amount <= 0) throw new Exception('Amount must be more than zero.');
            if ($amount < $due['paid_amount'] - 0.01) throw new Exception('Amount cannot be less than what is already paid (' . ll_money($due['paid_amount']) . ').');
            $pdo->prepare("UPDATE landlord_dues SET amount = ?, is_manual = 1 WHERE id = ?")->execute([$amount, $due['id']]);
            recalcLandlordDue($pdo, $due['id']);
            logActivity('update', 'landlord_due', $due['id'], 'Rent due ' . $due['due_date'] . ' changed from ' . ll_money($due['amount']) . ' to ' . ll_money($amount));
            $back('msg=due_updated', 'dues');
        }

        elseif ($action === 'waive_due' || $action === 'unwaive_due') {
            requirePermission('landlords', 'edit');
            $due = llDueForLandlord($pdo, intval($_POST['due_id'] ?? 0), $id);
            if (!$due) throw new Exception('Rent due not found.');
            if ($action === 'waive_due') {
                if ($due['paid_amount'] > 0) throw new Exception('A part-paid due cannot be waived.');
                $pdo->prepare("UPDATE landlord_dues SET status = 'waived' WHERE id = ?")->execute([$due['id']]);
            } else {
                $pdo->prepare("UPDATE landlord_dues SET status = 'pending' WHERE id = ? AND status = 'waived'")->execute([$due['id']]);
                recalcLandlordDue($pdo, $due['id']);
            }
            logActivity($action === 'waive_due' ? 'waive' : 'unwaive', 'landlord_due', $due['id'], 'Rent due ' . $due['due_date'] . ' of ' . $landlord['name']);
            $back('msg=due_updated', 'dues');
        }

        elseif ($action === 'approve_payment' || $action === 'reject_payment') {
            if (!$isAdmin) throw new Exception('Only an admin can approve payments.');
            $stmt = $pdo->prepare("SELECT * FROM landlord_payments WHERE id = ? AND landlord_id = ?");
            $stmt->execute([intval($_POST['payment_id'] ?? 0), $id]);
            $pay = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$pay) throw new Exception('Payment not found.');
            $new = $action === 'approve_payment' ? 'approved' : 'rejected';
            $pdo->prepare("UPDATE landlord_payments SET approval_status = ?, approved_by = ?, approved_at = NOW() WHERE id = ?")->execute([$new, $uid, $pay['id']]);
            recalcLandlordDue($pdo, $pay['due_id']);
            logActivity($new === 'approved' ? 'approve' : 'reject', 'landlord_payment', $pay['id'], ucfirst($new) . ' rent payment ' . ll_money($pay['gross_amount']));
            $back('msg=payment_' . $new, 'payments');
        }

        elseif ($action === 'delete_payment') {
            requirePermission('landlords', 'delete');
            $stmt = $pdo->prepare("SELECT * FROM landlord_payments WHERE id = ? AND landlord_id = ?");
            $stmt->execute([intval($_POST['payment_id'] ?? 0), $id]);
            $pay = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$pay) throw new Exception('Payment not found.');
            include_once __DIR__ . '/../../includes/trash_helper.php';
            move_row_to_trash($pdo, 'landlord_payments', 'id', $pay['id'], $uid, 'Rent payment deleted from landlord page');
            recalcLandlordDue($pdo, $pay['due_id']);
            logActivity('delete', 'landlord_payment', $pay['id'], 'Deleted rent payment ' . ll_money($pay['gross_amount']));
            $back('msg=payment_deleted', 'payments');
        }

        elseif ($action === 'terminate_agreement') {
            requirePermission('landlords', 'edit');
            $stmt = $pdo->prepare("SELECT * FROM landlord_agreements WHERE id = ? AND landlord_id = ?");
            $stmt->execute([intval($_POST['agreement_id'] ?? 0), $id]);
            $ag = $stmt->fetch(PDO::FETCH_ASSOC);
            $date = ll_date($_POST['terminated_on'] ?? '');
            if (!$ag) throw new Exception('Agreement not found.');
            if ($ag['status'] !== 'active') throw new Exception('Only an active agreement can be terminated.');
            if (!$date || $date < $ag['start_date'] || $date > $ag['end_date']) throw new Exception('Termination date must be within the agreement period.');
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE landlord_agreements SET status = 'terminated', terminated_on = ? WHERE id = ?")->execute([$date, $ag['id']]);
            generateLandlordDues($pdo, $ag['id']);
            $pdo->commit();
            logActivity('terminate', 'landlord_agreement', $ag['id'], 'Terminated ' . $ag['agreement_no'] . ' on ' . $date);
            $back('msg=terminated', 'agreements');
        }

        elseif ($action === 'delete_agreement') {
            requirePermission('landlords', 'delete');
            $stmt = $pdo->prepare("SELECT * FROM landlord_agreements WHERE id = ? AND landlord_id = ?");
            $stmt->execute([intval($_POST['agreement_id'] ?? 0), $id]);
            $ag = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ag) throw new Exception('Agreement not found.');
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM landlord_payments WHERE agreement_id = ? AND approval_status <> 'rejected'");
            $stmt->execute([$ag['id']]);
            if ($stmt->fetchColumn() > 0) throw new Exception('This agreement has payments recorded. Terminate it instead of deleting.');
            include_once __DIR__ . '/../../includes/trash_helper.php';
            $pdo->beginTransaction();
            // Schedule rows are derived data: they are rebuilt automatically if the agreement is restored from Trash
            $pdo->prepare("DELETE FROM landlord_dues WHERE agreement_id = ? AND paid_amount = 0")->execute([$ag['id']]);
            $pdo->commit();
            move_row_to_trash($pdo, 'landlord_agreements', 'id', $ag['id'], $uid, 'Agreement deleted from landlord page');
            logActivity('delete', 'landlord_agreement', $ag['id'], 'Deleted ' . $ag['agreement_no']);
            $back('msg=agreement_deleted', 'agreements');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $back('error=' . urlencode($e->getMessage()));
    }
    exit;
}

// ---------- Data ----------
$agreements = $pdo->prepare("
    SELECT a.*, s.site_code, s.name AS site_name, s.city AS site_city,
      (SELECT GROUP_CONCAT(l2.name ORDER BY l2.name SEPARATOR ', ') FROM landlord_agreements a2 JOIN landlords l2 ON l2.id = a2.landlord_id
        WHERE a2.site_id = a.site_id AND a2.landlord_id <> a.landlord_id AND a2.status = 'active' AND a2.end_date >= CURDATE()) AS co_owners,
      (SELECT COUNT(*) FROM landlord_dues d WHERE d.agreement_id = a.id) AS due_count
    FROM landlord_agreements a JOIN sites s ON s.id = a.site_id
    WHERE a.landlord_id = ?
    ORDER BY (a.status = 'active') DESC, a.end_date DESC");
$agreements->execute([$id]);
$agreements = $agreements->fetchAll(PDO::FETCH_ASSOC);

// Self-heal: an agreement restored from Trash has no schedule yet
foreach ($agreements as &$a) {
    if ((int)$a['due_count'] === 0) { generateLandlordDues($pdo, $a['id']); }
}
unset($a);

$dues = $pdo->prepare("
    SELECT d.*, a.agreement_no, a.status AS ag_status, s.site_code, s.name AS site_name
    FROM landlord_dues d JOIN landlord_agreements a ON a.id = d.agreement_id JOIN sites s ON s.id = a.site_id
    WHERE a.landlord_id = ?
    ORDER BY d.due_date, s.site_code");
$dues->execute([$id]);
$dues = $dues->fetchAll(PDO::FETCH_ASSOC);

$payments = $pdo->prepare("
    SELECT p.*, d.period_from, d.period_to, a.agreement_no, s.site_code, u.name AS created_by_name
    FROM landlord_payments p
    LEFT JOIN landlord_dues d ON d.id = p.due_id
    LEFT JOIN landlord_agreements a ON a.id = p.agreement_id
    LEFT JOIN sites s ON s.id = a.site_id
    LEFT JOIN users u ON u.id = p.created_by
    WHERE p.landlord_id = ?
    ORDER BY p.payment_date DESC, p.id DESC");
$payments->execute([$id]);
$payments = $payments->fetchAll(PDO::FETCH_ASSOC);

$today = date('Y-m-d');
$sum = ['annual' => 0, 'sites' => 0, 'overdue' => 0, 'next' => null, 'paid_fy' => 0, 'pending_approval' => 0];
foreach ($agreements as $a) {
    if ($a['status'] === 'active' && $a['end_date'] >= $today) { $sum['annual'] += $a['rent_amount']; $sum['sites']++; }
}
foreach ($dues as $d) {
    if (!in_array($d['status'], ['pending', 'partial'], true) || $d['ag_status'] === 'terminated' && $d['due_date'] > $today) continue;
    if ($d['due_date'] < $today) $sum['overdue'] += $d['amount'] - $d['paid_amount'];
    elseif (!$sum['next']) $sum['next'] = $d;
}
$llFy = fyRange(); // FY chosen in the header
foreach ($payments as $p) {
    if ($p['approval_status'] === 'approved' && $p['payment_date'] >= $llFy['from'] && $p['payment_date'] <= $llFy['to']) $sum['paid_fy'] += $p['gross_amount'];
    if ($p['approval_status'] === 'pending_approval') $sum['pending_approval']++;
}
$showAllDues = isset($_GET['all_dues']);
$visibleDues = $showAllDues ? $dues : array_filter($dues, fn($d) =>
    in_array($d['status'], ['pending', 'partial'], true) || $d['due_date'] >= date('Y-m-d', strtotime('-12 months')));

$canAddLL = canAdd('landlords'); $canEditLL = canEdit('landlords'); $canDeleteLL = canDelete('landlords');
$messages = [
    'created' => 'Landlord added. Now add an agreement for each site.', 'saved' => 'Landlord details saved.',
    'agreement_saved' => 'Agreement saved and rent schedule updated.', 'paid' => 'Payment recorded.',
    'paid_pending' => 'Payment recorded and sent to admin for approval.', 'due_updated' => 'Rent due updated.',
    'payment_approved' => 'Payment approved.', 'payment_rejected' => 'Payment rejected.', 'payment_deleted' => 'Payment moved to Trash.',
    'terminated' => 'Agreement terminated. Dues after the termination date were removed.', 'agreement_deleted' => 'Agreement moved to Trash.',
];

$activePage = 'landlords';
$pageTitle = $landlord['name'] . ' · Landlord';
$llReturn = 'view';
include_once __DIR__ . '/../../includes/header.php';
$inputStyle = 'width:100%;padding:0.6rem;border:1px solid #cbd5e1;border-radius:6px;box-sizing:border-box;font-family:inherit;';
$labelStyle = 'display:block;margin-bottom:0.35rem;font-weight:700;font-size:0.75rem;color:#475569;text-transform:uppercase;letter-spacing:0.03em;';
$freqs = landlordFrequencies();
?>
<style>
.ll-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 1rem; margin-bottom: 1.25rem; }
.ll-stat { background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 0.9rem 1rem; }
.ll-stat .k { font-size: 0.68rem; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: 0.04em; }
.ll-stat .v { font-size: 1.2rem; font-weight: 900; color: #0f172a; margin-top: 0.2rem; }
.ll-info { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 0.75rem 1.5rem; font-size: 0.85rem; }
.ll-info .k { font-size: 0.68rem; font-weight: 800; color: #94a3b8; text-transform: uppercase; }
.ll-info .v { color: #1e293b; font-weight: 600; word-break: break-word; }
.ll-h3 { margin: 0; font-size: 1rem; font-weight: 800; color: #0f172a; }
.ll-sub { font-size: 0.72rem; color: #64748b; }
.ll-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.9rem 1rem; }
.ll-grid .full { grid-column: 1 / -1; }
.ll-section { grid-column: 1 / -1; font-weight: 800; color: #0f172a; font-size: 0.85rem; border-bottom: 1px solid #e2e8f0; padding-bottom: 0.35rem; margin-top: 0.5rem; }
.ll-act { background: none; border: none; color: var(--primary); font-weight: 700; font-size: 0.75rem; cursor: pointer; padding: 2px 6px; text-decoration: none; }
.ll-btn { display: inline-flex; align-items: center; gap: 5px; padding: 5px 10px; border-radius: 7px; font-size: 0.72rem; font-weight: 700; border: 1px solid #e2e8f0; background: #fff; color: #334155; cursor: pointer; text-decoration: none; white-space: nowrap; font-family: inherit; line-height: 1.2; }
.ll-btn:hover { background: #f8fafc; border-color: #cbd5e1; }
.ll-btn.primary { background: var(--primary); border-color: var(--primary); color: #fff; }
.ll-btn.primary:hover { filter: brightness(0.95); }
.ll-btn.danger { color: #dc2626; border-color: #fecaca; }
.ll-btn.danger:hover { background: #fef2f2; }
.ll-actions { display: flex; gap: 6px; flex-wrap: wrap; justify-content: flex-end; min-width: 120px; }
.ll-link { display: inline-block; margin-top: 4px; font-size: 0.72rem; font-weight: 700; color: var(--primary); text-decoration: none; }
a.btn { text-decoration: none; }
@media (max-width: 640px) {
    .ll-grid { grid-template-columns: 1fr; }
    .ll-topbar .ll-back { display: none; }                      /* the header already has a back button */
    .ll-topbar-actions { width: 100%; flex-wrap: nowrap !important; }
    .ll-topbar-actions > * { flex: 1; justify-content: center; text-align: center; padding-left: 0.5rem; padding-right: 0.5rem; }
    .ll-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
<?php echo landlordMobileTableCss(); ?>

<div class="ll-topbar" style="display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap; margin-bottom:1rem;">
    <a href="index.php" class="btn ll-back" style="background:#f1f5f9; color:#475569;"><i class="fas fa-arrow-left"></i> All Landlords</a>
    <div class="ll-topbar-actions" style="display:flex; gap:0.5rem; flex-wrap:wrap;">
        <?php if ($canEditLL): ?><button class="btn" style="background:#f1f5f9; color:#334155;" onclick='openLandlordModal(<?php echo json_encode($landlord, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)'><i class="fas fa-edit"></i> Edit Details</button><?php endif; ?>
        <?php if ($canAddLL): ?><a class="btn btn-primary" href="agreement.php?landlord_id=<?php echo (int)$id; ?>"><i class="fas fa-file-signature"></i> Add Agreement</a><?php endif; ?>
    </div>
</div>

<?php if (isset($_GET['msg'], $messages[$_GET['msg']])): ?>
    <div style="padding:0.85rem 1rem; background:#dcfce7; color:#166534; border:1px solid #bbf7d0; border-radius:8px; margin-bottom:1rem;"><?php echo ll_h($messages[$_GET['msg']]); ?></div>
<?php endif; ?>
<?php if (isset($_GET['error'])): ?>
    <div style="padding:0.85rem 1rem; background:#fee2e2; color:#991b1b; border:1px solid #fecaca; border-radius:8px; margin-bottom:1rem;"><?php echo ll_h($_GET['error']); ?></div>
<?php endif; ?>

<div class="card" style="margin-bottom:1.25rem;">
    <div style="display:flex; align-items:center; gap:0.75rem; margin-bottom:1rem; flex-wrap:wrap;">
        <h2 style="margin:0;"><?php echo ll_h($landlord['name']); ?></h2>
        <span style="font-weight:800; color:#0f766e;"><?php echo ll_h($landlord['landlord_code']); ?></span>
        <?php echo $landlord['status'] === 'active' ? landlordBadge(['Active', '#166534', '#dcfce7']) : landlordBadge(['Inactive', '#475569', '#f1f5f9']); ?>
    </div>
    <div class="ll-info">
        <div><div class="k">Contact</div><div class="v"><?php echo ll_h($landlord['contact_person'] ?: '—'); ?></div></div>
        <div><div class="k">Phone</div><div class="v"><?php echo ll_h(trim($landlord['phone'] . ($landlord['alt_phone'] ? ' / ' . $landlord['alt_phone'] : '')) ?: '—'); ?></div></div>
        <div><div class="k">Email</div><div class="v"><?php echo ll_h($landlord['email'] ?: '—'); ?></div></div>
        <div><div class="k">PAN</div><div class="v"><?php echo ll_h($landlord['pan'] ?: '—'); ?></div></div>
        <div><div class="k">Address</div><div class="v"><?php echo ll_h(implode(', ', array_filter([$landlord['address'], $landlord['city'], $landlord['district'], $landlord['state'], $landlord['pincode']]))) ?: '—'; ?></div></div>
        <div><div class="k">Bank</div><div class="v"><?php
            $bank = array_filter([$landlord['bank_account_name'], $landlord['bank_account_no'] ? 'A/c ' . $landlord['bank_account_no'] : '', $landlord['bank_ifsc'], $landlord['bank_name']]);
            echo $bank ? ll_h(implode(' · ', $bank)) : '—'; ?></div></div>
        <div><div class="k">UPI</div><div class="v"><?php echo ll_h($landlord['upi_id'] ?: '—'); ?></div></div>
        <?php if ($landlord['notes']): ?><div><div class="k">Notes</div><div class="v"><?php echo nl2br(ll_h($landlord['notes'])); ?></div></div><?php endif; ?>
    </div>
</div>

<div class="ll-stats">
    <div class="ll-stat"><div class="k">Sites (Running)</div><div class="v"><?php echo (int)$sum['sites']; ?></div></div>
    <div class="ll-stat"><div class="k">Annual Rent</div><div class="v"><?php echo ll_money($sum['annual']); ?></div></div>
    <div class="ll-stat"><div class="k">Next Due</div><div class="v" style="font-size:1rem;"><?php echo $sum['next'] ? ll_dmy($sum['next']['due_date']) . '<div class="ll-sub">' . ll_money($sum['next']['amount'] - $sum['next']['paid_amount']) . '</div>' : '—'; ?></div></div>
    <div class="ll-stat"><div class="k">Overdue</div><div class="v" style="color:<?php echo $sum['overdue'] > 0 ? '#b91c1c' : '#0f172a'; ?>;"><?php echo ll_money($sum['overdue']); ?></div></div>
    <div class="ll-stat"><div class="k">Paid in <?php echo $llFy['label']; ?></div><div class="v"><?php echo ll_money($sum['paid_fy']); ?></div></div>
</div>

<!-- Agreements -->
<div class="card" id="agreements" style="margin-bottom:1.25rem;">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
        <div><h3 class="ll-h3">Agreements</h3><div class="ll-sub">One agreement per site. Co-owners of a site have their own agreements.</div></div>
    </div>
    <div class="table-responsive">
        <table class="table ll-table ll-t-agreements">
            <thead><tr><th>Agreement</th><th>Site</th><th>Period &amp; Terms</th><th style="text-align:right;">Annual Rent</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($agreements as $a): $state = landlordAgreementState($a);
                $terms = ($freqs[$a['payment_frequency']]['label'] ?? $a['payment_frequency']) . ', ' . ($a['payment_timing'] === 'arrears' ? 'in arrears' : 'in advance');
                if ((float)$a['escalation_pct'] > 0) $terms .= ' · +' . rtrim(rtrim($a['escalation_pct'], '0'), '.') . '% every ' . (int)$a['escalation_every_years'] . ' yr';
                if ($a['notice_days']) $terms .= ' · ' . (int)$a['notice_days'] . ' days notice'; ?>
                <tr>
                    <td style="white-space:nowrap;"><strong><?php echo ll_h($a['agreement_no']); ?></strong>
                        <div style="margin-top:4px;"><?php echo landlordBadge($state); ?></div>
                        <?php if ($a['agreement_file']): ?><a href="<?php echo BASE_URL . ll_h($a['agreement_file']); ?>" target="_blank" class="ll-link"><i class="fas fa-paperclip"></i> Agreement copy</a><?php endif; ?>
                    </td>
                    <td><strong><?php echo ll_h($a['site_code']); ?></strong> · <?php echo ll_h($a['site_name']); ?>
                        <div class="ll-sub"><?php echo ll_h($a['site_city']); ?></div>
                        <?php if ($a['co_owners']): ?><div class="ll-sub" style="color:#6d28d9;"><i class="fas fa-user-friends"></i> Co-owners: <?php echo ll_h($a['co_owners']); ?></div><?php endif; ?></td>
                    <td><span style="white-space:nowrap;"><?php echo ll_dmy($a['start_date']); ?> –</span> <span style="white-space:nowrap;"><?php echo ll_dmy($a['end_date']); ?></span>
                        <?php if ($a['terminated_on']): ?><div class="ll-sub" style="color:#b91c1c;">Ended <?php echo ll_dmy($a['terminated_on']); ?></div><?php endif; ?>
                        <div class="ll-sub"><?php echo ll_h($terms); ?></div></td>
                    <td style="text-align:right; font-weight:800; white-space:nowrap;"><?php echo ll_money($a['rent_amount']); ?></td>
                    <td><div class="ll-actions">
                        <?php if ($canEditLL): ?><a class="ll-btn" href="agreement.php?id=<?php echo (int)$a['id']; ?>"><i class="fas fa-pen"></i> Edit</a><?php endif; ?>
                        <?php if ($canAddLL && $a['status'] === 'active'): ?><a class="ll-btn primary" href="agreement.php?renew=<?php echo (int)$a['id']; ?>"><i class="fas fa-redo"></i> Renew</a><?php endif; ?>
                        <?php if ($canEditLL && $a['status'] === 'active'): ?><button class="ll-btn" onclick="terminateAgreement(<?php echo (int)$a['id']; ?>, '<?php echo ll_h($a['agreement_no']); ?>', '<?php echo $a['start_date']; ?>', '<?php echo $a['end_date']; ?>')"><i class="fas fa-ban"></i> Terminate</button><?php endif; ?>
                        <?php if ($canDeleteLL): ?><button class="ll-btn danger" title="Delete" onclick="confirmPost('Delete agreement <?php echo ll_h($a['agreement_no']); ?>?', 'It moves to Trash. Agreements with payments cannot be deleted — terminate them instead.', {action:'delete_agreement', agreement_id:<?php echo (int)$a['id']; ?>})"><i class="fas fa-trash"></i></button><?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$agreements): ?>
                <tr><td colspan="5" style="text-align:center; color:#94a3b8; padding:2rem;">No agreements yet.<?php if ($canAddLL): ?> <a href="agreement.php?landlord_id=<?php echo (int)$id; ?>">Add the first one</a>.<?php endif; ?></td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Rent schedule -->
<div class="card" id="dues" style="margin-bottom:1.25rem;">
    <div style="display:flex; justify-content:space-between; align-items:center; gap:1rem; flex-wrap:wrap; margin-bottom:1rem;">
        <div><h3 class="ll-h3">Rent Schedule</h3><div class="ll-sub">Created from the agreements. Change an amount by hand for a manual rent increase — it stays even if the agreement is edited.</div></div>
        <a class="ll-act" href="view.php?id=<?php echo (int)$id; ?><?php echo $showAllDues ? '' : '&all_dues=1'; ?>#dues"><?php echo $showAllDues ? 'Hide old paid dues' : 'Show all dues'; ?></a>
    </div>
    <div class="table-responsive">
        <table class="table ll-table ll-t-schedule">
            <thead><tr><th>Due Date</th><th>Site &amp; Period</th><th style="text-align:right;">Amount</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($visibleDues as $d): $bal = round($d['amount'] - $d['paid_amount'], 2); $open = in_array($d['status'], ['pending', 'partial'], true); ?>
                <tr<?php echo isset($_GET['pay']) && (int)$_GET['pay'] === (int)$d['id'] ? ' style="background:#fffbeb;"' : ''; ?>>
                    <td style="white-space:nowrap;"><strong><?php echo ll_dmy($d['due_date']); ?></strong>
                        <div style="margin-top:4px;"><?php echo landlordBadge(landlordDueState($d)); ?></div></td>
                    <td><strong><?php echo ll_h($d['site_code']); ?></strong> <span class="ll-sub" style="white-space:nowrap;"><?php echo ll_h($d['agreement_no']); ?></span>
                        <div class="ll-sub"><span style="white-space:nowrap;"><?php echo ll_dmy($d['period_from']); ?> –</span> <span style="white-space:nowrap;"><?php echo ll_dmy($d['period_to']); ?></span></div></td>
                    <td style="text-align:right; white-space:nowrap;">
                        <strong style="font-size:0.95rem;"><?php echo ll_money($d['amount']); ?></strong><?php if ($d['is_manual']): ?> <i class="fas fa-pen" title="Amount changed by hand" style="color:#94a3b8; font-size:0.65rem;"></i><?php endif; ?>
                        <div class="ll-sub">
                            <?php if ($d['status'] === 'waived'): ?>Waived
                            <?php elseif ($d['status'] === 'paid'): ?>Fully paid
                            <?php else: ?><?php echo (float)$d['paid_amount'] > 0 ? 'Paid ' . ll_money($d['paid_amount']) : 'Unpaid'; ?> · <span style="color:#b91c1c; font-weight:700;">Due <?php echo ll_money($bal); ?></span><?php endif; ?>
                        </div></td>
                    <td><div class="ll-actions">
                        <?php if ($open && $canAddLL): ?>
                            <button class="ll-btn primary" onclick='openPayment(<?php echo json_encode(['id' => (int)$d['id'], 'label' => $d['site_code'] . ' · ' . ll_dmy($d['period_from']) . ' – ' . ll_dmy($d['period_to']), 'balance' => $bal], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>)'><i class="fas fa-money-bill-wave"></i> Pay</button>
                        <?php endif; ?>
                        <?php if ($open && $canEditLL): ?>
                            <button class="ll-btn" title="Change amount (manual rent increase)" onclick="editDueAmount(<?php echo (int)$d['id']; ?>, <?php echo (float)$d['amount']; ?>, <?php echo (float)$d['paid_amount']; ?>)"><i class="fas fa-pen"></i> Amount</button>
                            <?php if ((float)$d['paid_amount'] == 0): ?><button class="ll-btn" title="Waive this due" onclick="confirmPost('Waive this due?', 'Use this when the landlord will not be paid for this period.', {action:'waive_due', due_id:<?php echo (int)$d['id']; ?>})">Waive</button><?php endif; ?>
                        <?php elseif ($d['status'] === 'waived' && $canEditLL): ?>
                            <button class="ll-btn" onclick="confirmPost('Undo waiver?', 'The due becomes payable again.', {action:'unwaive_due', due_id:<?php echo (int)$d['id']; ?>})"><i class="fas fa-undo"></i> Undo Waive</button>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$visibleDues): ?><tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:2rem;">No rent dues.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Payments -->
<div class="card" id="payments">
    <div style="margin-bottom:1rem;"><h3 class="ll-h3">Payments<?php if ($sum['pending_approval']): ?> <?php echo landlordBadge([$sum['pending_approval'] . ' awaiting approval', '#b45309', '#fef3c7']); ?><?php endif; ?></h3></div>
    <div class="table-responsive">
        <table class="table ll-table ll-t-payments">
            <thead><tr><th>Date</th><th>Site &amp; Period</th><th style="text-align:right;">Amount</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($payments as $p):
                $pState = ['approved' => ['Approved', '#166534', '#dcfce7'], 'pending_approval' => ['Awaiting Approval', '#b45309', '#fef3c7'], 'rejected' => ['Rejected', '#b91c1c', '#fee2e2']][$p['approval_status']]; ?>
                <tr>
                    <td style="white-space:nowrap;"><strong><?php echo ll_dmy($p['payment_date']); ?></strong>
                        <div style="margin-top:4px;"><?php echo landlordBadge($pState); ?></div>
                        <div class="ll-sub">by <?php echo ll_h($p['created_by_name'] ?: '—'); ?></div></td>
                    <td><strong><?php echo ll_h($p['site_code'] ?: '—'); ?></strong>
                        <div class="ll-sub"><?php echo $p['period_from'] ? ll_dmy($p['period_from']) . ' – ' . ll_dmy($p['period_to']) : ''; ?></div>
                        <?php if ($p['notes']): ?><div class="ll-sub"><em><?php echo ll_h($p['notes']); ?></em></div><?php endif; ?></td>
                    <td style="text-align:right;"><strong style="font-size:0.95rem; white-space:nowrap;"><?php echo ll_money($p['gross_amount']); ?></strong>
                        <div class="ll-sub"><?php echo ll_h($p['payment_mode'] ?: '—'); ?><?php echo $p['reference_no'] ? ' · ' . ll_h($p['reference_no']) : ''; ?></div>
                        <?php if ($p['receipt_file']): ?><a class="ll-link" target="_blank" href="<?php echo BASE_URL . ll_h($p['receipt_file']); ?>"><i class="fas fa-paperclip"></i> Receipt</a><?php endif; ?></td>
                    <td><div class="ll-actions">
                        <?php if ($isAdmin && $p['approval_status'] === 'pending_approval'): ?>
                            <button class="ll-btn primary" onclick="confirmPost('Approve this payment?', '', {action:'approve_payment', payment_id:<?php echo (int)$p['id']; ?>})"><i class="fas fa-check"></i> Approve</button>
                            <button class="ll-btn danger" onclick="confirmPost('Reject this payment?', 'It will not count towards the due.', {action:'reject_payment', payment_id:<?php echo (int)$p['id']; ?>})">Reject</button>
                        <?php endif; ?>
                        <?php if ($canDeleteLL): ?>
                            <button class="ll-btn danger" title="Delete" onclick="confirmPost('Delete this payment?', 'It moves to Trash and the due becomes unpaid again.', {action:'delete_payment', payment_id:<?php echo (int)$p['id']; ?>})"><i class="fas fa-trash"></i></button>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$payments): ?><tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:2rem;">No payments recorded yet.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Record payment modal -->
<div id="payModal" style="display:none; position:fixed; inset:0; z-index:1000; background:rgba(15,23,42,0.55); overflow-y:auto; padding:2rem 1rem;">
    <div style="background:#fff; margin:0 auto; padding:1.75rem; border-radius:14px; max-width:560px; position:relative;">
        <span onclick="document.getElementById('payModal').style.display='none'" style="cursor:pointer; position:absolute; right:1.25rem; top:1rem; font-size:1.6rem; color:#64748b;">&times;</span>
        <h2 style="margin:0 0 0.35rem;">Record Rent Payment</h2>
        <div id="payLabel" class="ll-sub" style="margin:0 0 1.25rem; font-size:0.85rem;"></div>
        <form method="POST" enctype="multipart/form-data">
            <?php echo CsrfToken::getField(); ?>
            <input type="hidden" name="action" value="record_payment">
            <input type="hidden" name="landlord_id" value="<?php echo (int)$id; ?>">
            <input type="hidden" name="due_id" id="pay_due">
            <div class="ll-grid">
                <div><label style="<?php echo $labelStyle; ?>">Amount Paid (₹) *</label><input type="number" name="amount" id="pay_amount" required min="0.01" step="any" style="<?php echo $inputStyle; ?>"></div>
                <div><label style="<?php echo $labelStyle; ?>">Payment Date *</label><input type="date" name="payment_date" required max="<?php echo $today; ?>" value="<?php echo $today; ?>" style="<?php echo $inputStyle; ?>"></div>
                <div><label style="<?php echo $labelStyle; ?>">Mode</label>
                    <select name="payment_mode" style="<?php echo $inputStyle; ?>">
                        <?php foreach (['Bank Transfer', 'UPI', 'Cheque', 'Cash'] as $m): ?><option><?php echo $m; ?></option><?php endforeach; ?>
                    </select></div>
                <div><label style="<?php echo $labelStyle; ?>">Reference / UTR / Cheque No.</label><input type="text" name="reference_no" maxlength="100" style="<?php echo $inputStyle; ?>"></div>
                <div class="full"><label style="<?php echo $labelStyle; ?>">Receipt (PDF / JPG / PNG)</label><input type="file" name="receipt_file" accept=".pdf,.jpg,.jpeg,.png" style="<?php echo $inputStyle; ?>"></div>
                <div class="full"><label style="<?php echo $labelStyle; ?>">Notes</label><textarea name="notes" rows="2" style="<?php echo $inputStyle; ?>"></textarea></div>
            </div>
            <?php if (!$isAdmin): ?><p class="ll-sub" style="margin-top:0.75rem;">Your entry will be sent to the admin for approval before it counts as paid.</p><?php endif; ?>
            <div style="text-align:right; margin-top:1.25rem;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-check"></i> Save Payment</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/landlord_form_modal.php'; ?>

<script>
const LL_CSRF = <?php echo json_encode(CsrfToken::getToken()); ?>;
const LL_ID = <?php echo (int)$id; ?>;
function postAction(fields) {
    const f = document.createElement('form');
    f.method = 'POST'; f.action = 'view.php?id=' + LL_ID;
    Object.entries(Object.assign({ csrf_token: LL_CSRF, landlord_id: LL_ID }, fields)).forEach(([k, v]) => {
        const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i);
    });
    document.body.appendChild(f); f.submit();
}
function confirmPost(title, text, fields) {
    Swal.fire({ title, text, icon: 'question', showCancelButton: true, confirmButtonColor: '#0f766e', cancelButtonColor: '#94a3b8', confirmButtonText: 'Yes' })
        .then(r => { if (r.isConfirmed) postAction(fields); });
}
function openPayment(d) {
    document.getElementById('pay_due').value = d.id;
    document.getElementById('pay_amount').value = d.balance;
    document.getElementById('pay_amount').max = d.balance;
    document.getElementById('payLabel').textContent = d.label + ' · Balance ₹' + Number(d.balance).toLocaleString('en-US', { maximumFractionDigits: 2 });
    document.getElementById('payModal').style.display = 'block';
}
function editDueAmount(id, amount, paid) {
    Swal.fire({
        title: 'Change due amount', input: 'number', inputValue: amount,
        inputAttributes: { min: Math.max(paid, 0.01), step: 'any' },
        text: 'Use this for a manual rent increase or correction. ' + (paid > 0 ? 'Already paid: ₹' + paid : ''),
        showCancelButton: true, confirmButtonColor: '#0f766e', confirmButtonText: 'Save',
        inputValidator: v => (!v || parseFloat(v) <= 0) ? 'Enter an amount' : (parseFloat(v) < paid ? 'Cannot be less than the amount already paid' : undefined)
    }).then(r => { if (r.isConfirmed) postAction({ action: 'edit_due_amount', due_id: id, amount: r.value }); });
}
<?php
// Opened from the dashboard / dues register with ?pay=<due id>: open the payment form for that due
$autoPay = null;
if ($canAddLL && isset($_GET['pay'])) {
    foreach ($dues as $d) {
        if ((int)$d['id'] === intval($_GET['pay']) && in_array($d['status'], ['pending', 'partial'], true)) {
            $autoPay = ['id' => (int)$d['id'], 'label' => $d['site_code'] . ' · ' . ll_dmy($d['period_from']) . ' – ' . ll_dmy($d['period_to']), 'balance' => round($d['amount'] - $d['paid_amount'], 2)];
        }
    }
}
if ($autoPay): ?>
document.addEventListener('DOMContentLoaded', () => openPayment(<?php echo json_encode($autoPay, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>));
<?php endif; ?>
function terminateAgreement(id, no, start, end) {
    Swal.fire({
        title: 'Terminate ' + no + '?', html: 'Rent dues after this date are removed. Paid dues stay.',
        input: 'date', inputValue: new Date().toISOString().slice(0, 10), inputAttributes: { min: start, max: end },
        showCancelButton: true, confirmButtonColor: '#dc2626', confirmButtonText: 'Terminate',
        inputValidator: v => (!v || v < start || v > end) ? 'Pick a date within the agreement period' : undefined
    }).then(r => { if (r.isConfirmed) postAction({ action: 'terminate_agreement', agreement_id: id, terminated_on: r.value }); });
}
</script>

<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
