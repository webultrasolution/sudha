<?php
$activePage = 'ledger';
$pageTitle = 'Financials - Account Ledgers';
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
include_once __DIR__ . '/../../includes/outstanding_functions.php';
include_once __DIR__ . '/../../includes/fy_functions.php';

// Enforce View Permission at Page Level
requirePermission('financials', 'view');

include_once __DIR__ . '/../../includes/header.php';

$type = (($_GET['type'] ?? '') === 'vendor') ? 'vendor' : 'client';
$activeEntityId = $_SESSION['active_entity_id'] ?? null;
// Period = FY chosen in the header (or ?period=all). Dues from earlier years are carried in as the opening balance.
$period = statementPeriodFromRequest();
$byPeriod = (bool)$period['from'];

// Fetch Partners based on type
$stmt = $pdo->prepare("SELECT id, name, city, gstin, contact_person, phone, email FROM partners WHERE type = ? ORDER BY name ASC");
$stmt->execute([$type]);
$partners = $stmt->fetchAll();
?>

<div style="margin-bottom: 2rem;">
    <h1 style="font-size: 1.75rem; font-weight: 800; color: #0f172a; margin: 0;">Account Ledgers</h1>
    <p style="color: #64748b; margin-top: 0.25rem;">Comprehensive financial statement tracking for all partners.</p>
</div>

<div style="display: flex; gap: 1rem; margin-bottom: 1.5rem;">
    <a href="?type=client<?php echo $byPeriod ? '' : '&period=all'; ?>" class="btn" style="flex: 1; text-align: center; padding: 1rem; border-radius: 12px; font-weight: 700; text-decoration: none; border: 2px solid <?php echo $type == 'client' ? 'var(--primary)' : '#e2e8f0'; ?>; background: <?php echo $type == 'client' ? '#f0fdfa' : 'white'; ?>; color: <?php echo $type == 'client' ? 'var(--primary)' : '#64748b'; ?>;">
        <i class="fas fa-user-tie"></i> CLIENT ACCOUNTS (RECEIVABLES)
    </a>
    <a href="?type=vendor<?php echo $byPeriod ? '' : '&period=all'; ?>" class="btn" style="flex: 1; text-align: center; padding: 1rem; border-radius: 12px; font-weight: 700; text-decoration: none; border: 2px solid <?php echo $type == 'vendor' ? 'var(--primary)' : '#e2e8f0'; ?>; background: <?php echo $type == 'vendor' ? '#f0fdfa' : 'white'; ?>; color: <?php echo $type == 'vendor' ? 'var(--primary)' : '#64748b'; ?>;">
        <i class="fas fa-truck-loading"></i> VENDOR ACCOUNTS (PAYABLES)
    </a>
</div>

<div style="margin-bottom: 1rem; display: flex; justify-content: space-between; align-items: center; gap: 1rem; flex-wrap: wrap;">
    <div style="display: flex; gap: 0.4rem; align-items: center; font-size: 0.8rem; color: #64748b; font-weight: 700;">
        <span>Period:</span>
        <a href="?type=<?php echo $type; ?>" style="padding: 0.4rem 0.7rem; border-radius: 8px; text-decoration: none; <?php echo $period['mode'] === 'fy' ? 'background:#0f766e;color:#fff;' : 'background:#f1f5f9;color:#334155;'; ?>"><?php echo fyRange()['label']; ?></a>
        <a href="?type=<?php echo $type; ?>&period=all" style="padding: 0.4rem 0.7rem; border-radius: 8px; text-decoration: none; <?php echo $period['mode'] === 'all' ? 'background:#0f766e;color:#fff;' : 'background:#f1f5f9;color:#334155;'; ?>">All time</a>
        <?php if ($byPeriod): ?><span style="font-weight: 600;">&middot; Opening = dues carried in from before <?php echo date('d M Y', strtotime($period['from'])); ?></span><?php endif; ?>
    </div>
    <input type="text" id="ledgerSearch" placeholder="Search partners..." style="padding: 0.6rem 1rem; border-radius: 8px; border: 1px solid #e2e8f0; width: 300px; font-size: 0.9rem;" onkeyup="filterLedger()">
</div>

<div class="card" style="padding: 0; overflow: hidden; border-radius: 12px; border: 1px solid #e2e8f0; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);">
    <table class="table" id="ledgerTable" style="margin: 0; width: 100%; border-collapse: collapse;">
        <thead>
            <tr style="background: #f8fafc; border-bottom: 2px solid #e2e8f0;">
                <th style="padding: 1rem; text-align: left; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;">Name</th>
                <th style="padding: 1rem; text-align: left; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;">Location</th>
                <?php if ($byPeriod): ?>
                <th style="padding: 1rem; text-align: right; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;">Opening (b/f)</th>
                <?php endif; ?>
                <th style="padding: 1rem; text-align: right; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;"><?php echo $byPeriod ? 'Billed in FY' : 'Total Billed'; ?></th>
                <th style="padding: 1rem; text-align: right; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;"><?php echo $byPeriod ? 'Paid in FY' : 'Total Paid'; ?></th>
                <th style="padding: 1rem; text-align: right; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;"><?php echo $byPeriod ? 'Closing Balance' : 'Net Balance'; ?></th>
                <th style="padding: 1rem; text-align: right; font-size: 0.75rem; text-transform: uppercase; color: #64748b; font-weight: 800;">Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($partners as $p): 
                // Same bills, payments and filters as the party ledger (partner_ledger.php), so these totals always
                // match that ledger's TOTAL BILLED / RECEIVED / OUTSTANDING cards (see includes/outstanding_functions.php)
                $ledgerTotals = getOutstandingStatement($pdo, $p['id'], $type, $activeEntityId, 0, null, $period['from'], $period['to']);
                $opening = $byPeriod ? $ledgerTotals['period']['opening'] : 0;
                $totalBilled = $byPeriod ? $ledgerTotals['period']['billed'] : $ledgerTotals['billed'];
                $totalPaid = $byPeriod ? $ledgerTotals['period']['received'] : $ledgerTotals['received'];
                $balance = $opening + $totalBilled - $totalPaid;
            ?>
            <tr class="ledger-row" style="background: #fff; border-bottom: 1px solid #f1f5f9;">
                <td style="padding: 1rem;">
                    <div style="font-weight: 700; color: #0f172a;"><?php echo $p['name']; ?></div>
                    <div style="font-size: 0.75rem; color: #94a3b8; font-family: monospace; display: flex; align-items: center; gap: 8px;">
                        <span>GST: <?php echo $p['gstin'] ?: 'NO-GST'; ?></span>
                    </div>
                    <div style="font-size: 0.75rem; color: #64748b; margin-top: 4px; display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <?php if (!empty($p['contact_person'])): ?>
                            <span style="background: #f1f5f9; padding: 1px 6px; border-radius: 4px; font-weight: 500; font-size: 0.7rem; color: #475569;">
                                <i class="fas fa-user" style="color: #94a3b8; margin-right: 3px;"></i><?php echo htmlspecialchars($p['contact_person']); ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!empty($p['phone'])): ?>
                            <a href="tel:<?php echo htmlspecialchars($p['phone']); ?>" style="color: #3b82f6; text-decoration: none; display: inline-flex; align-items: center; font-size: 0.7rem; font-weight: 600;">
                                <i class="fas fa-phone-alt" style="color: #94a3b8; margin-right: 3px;"></i><?php echo htmlspecialchars($p['phone']); ?>
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($p['email'])): ?>
                            <a href="mailto:<?php echo htmlspecialchars($p['email']); ?>" style="color: #3b82f6; text-decoration: none; display: inline-flex; align-items: center; font-size: 0.7rem; font-weight: 600;">
                                <i class="fas fa-envelope" style="color: #94a3b8; margin-right: 3px;"></i><?php echo htmlspecialchars($p['email']); ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </td>
                <td style="padding: 1rem; color: #64748b; font-weight: 500;"><?php echo $p['city']; ?></td>
                <?php if ($byPeriod): ?>
                <td style="padding: 1rem; text-align: right; font-weight: 600; color: #6366f1;"><?php echo formatCurrency(abs($opening)); ?><?php echo $opening < -0.009 ? ' ADV' : ''; ?></td>
                <?php endif; ?>
                <td style="padding: 1rem; text-align: right; font-weight: 600; color: #475569;"><?php echo formatCurrency($totalBilled); ?></td>
                <td style="padding: 1rem; text-align: right; font-weight: 600; color: #059669;"><?php echo formatCurrency($totalPaid); ?></td>
                <td style="padding: 1rem; text-align: right; font-weight: 800; color: <?php echo abs($balance) < 0.01 ? '#64748b' : ($balance > 0 ? '#e11d48' : '#059669'); ?>;">
                    <?php if (abs($balance) < 0.01): ?>
                        <?php echo formatCurrency(0); ?>
                    <?php elseif ($balance > 0): ?>
                        <?php echo formatCurrency($balance); ?> <?php echo ($type == 'client' ? 'DUE' : 'PAYABLE'); ?>
                    <?php else: ?>
                        <?php echo formatCurrency(abs($balance)); ?> ADV
                    <?php endif; ?>
                </td>
                <td style="padding: 1rem; text-align: right;">
                    <a href="partner_ledger.php?partner_id=<?php echo $p['id']; ?><?php echo $byPeriod ? '' : '&period=all'; ?>" class="btn-sm" style="text-decoration: none; background: #0f172a; color: white; padding: 0.5rem 1rem; border-radius: 8px; font-size: 0.7rem; font-weight: 700;">
                        OPEN STATEMENT
                    </a>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php if (empty($partners)): ?>
                <tr>
                    <td colspan="<?php echo $byPeriod ? 7 : 6; ?>" style="padding: 3rem; text-align: center; color: #94a3b8; font-weight: 500;">No <?php echo $type; ?> records found.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<style>
.ledger-row:hover { background: #f8fafc !important; }
</style>

<script>
function filterLedger() {
    const input = document.getElementById('ledgerSearch');
    const filter = input.value.toLowerCase();
    const table = document.getElementById('ledgerTable');
    const tr = table.getElementsByTagName('tr');

    for (let i = 1; i < tr.length; i++) { // Skip header
        if (tr[i].getElementsByTagName('td').length === 1 && tr[i].getElementsByTagName('td')[0].colSpan === 6) continue; // Skip "No records found"
        
        const td = tr[i].getElementsByTagName('td');
        let txtValue = "";
        for (let j = 0; j < td.length; j++) {
            txtValue += td[j].textContent || td[j].innerText;
        }
        if (txtValue.toLowerCase().indexOf(filter) > -1) {
            tr[i].style.display = "";
        } else {
            tr[i].style.display = "none";
        }
    }
}
</script>

<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
