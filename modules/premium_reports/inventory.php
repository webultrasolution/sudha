<?php
$activePage = 'reports';
$pageTitle = 'Inventory Reports (Premium)';
include_once __DIR__ . '/../../includes/header.php';
requirePermission('reports', 'view');
include_once __DIR__ . '/../../includes/analytics_functions.php';

$status = $_GET['status'] ?? 'available';

// Graceful fallback
$sites = [];
try {
    $sites = getInventoryStatus($pdo, $status);
} catch (Exception $e) {
    $sites = [];
}
?>

<div class="dashboard-container" style="padding: 20px; background: #f8fafc; min-height: 100vh;">

    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; background: white; padding: 15px 20px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.02); border: 1px solid #e2e8f0;">
        <div style="display: flex; align-items: center; gap: 10px;">
            <i class="fas fa-map-marked-alt" style="color: #0369a1; font-size: 1.5rem;"></i>
            <h3 style="margin: 0; font-size: 1.25rem; font-weight: 800; color: #1e293b;">Inventory Status</h3>
        </div>
        <a href="index.php" class="btn btn-secondary" style="padding: 6px 15px; border-radius: 8px; text-decoration: none; font-size: 0.85rem; font-weight: 600;">
            <i class="fas fa-arrow-left"></i> Hub
        </a>
    </div>

    <!-- Filters -->
    <div class="card" style="background: white; padding: 15px 20px; border-radius: 12px; margin-bottom: 20px; border: 1px solid #e2e8f0;">
        <form method="GET" style="display: flex; flex-wrap: wrap; gap: 15px; align-items: flex-end; margin: 0;">
            <div style="display: flex; flex-direction: column; gap: 5px;">
                <label style="font-size: 0.8rem; font-weight: 700; color: #64748b;">Site Status</label>
                <select name="status" style="padding: 8px 12px; border-radius: 8px; border: 1px solid #cbd5e1; outline: none; font-size: 0.9rem;">
                    <option value="available" <?php echo $status === 'available' ? 'selected' : ''; ?>>Available</option>
                    <option value="booked" <?php echo $status === 'booked' ? 'selected' : ''; ?>>Booked (Occupied)</option>
                    <option value="maintenance" <?php echo $status === 'maintenance' ? 'selected' : ''; ?>>Maintenance / Dead</option>
                </select>
            </div>
            <div>
                <button type="submit" class="btn btn-primary" style="padding: 8px 20px; border-radius: 8px; font-weight: 600;"><i class="fas fa-filter"></i> Apply Filter</button>
                <button type="button" onclick="window.print()" class="btn btn-secondary" style="padding: 8px 20px; border-radius: 8px; font-weight: 600; margin-left: 10px;"><i class="fas fa-print"></i> Print</button>
            </div>
        </form>
    </div>

    <!-- Data Table -->
    <div class="card" style="background: white; padding: 20px; border-radius: 12px; border: 1px solid #e2e8f0; overflow-x: auto;">
        <table class="table" style="width: 100%; border-collapse: collapse; min-width: 800px;">
            <thead>
                <tr style="border-bottom: 2px solid #e2e8f0; text-align: left;">
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b;">Site Code</th>
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b;">Name / Location</th>
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b;">City</th>
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b;">Type</th>
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b; text-align: right;">Card Rate (₹)</th>
                    <th style="padding: 12px; font-size: 0.85rem; color: #64748b; text-align: center;">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($sites)): ?>
                <tr>
                    <td colspan="6" style="text-align: center; padding: 30px; color: #94a3b8;">
                        <i class="fas fa-box-open" style="font-size: 2rem; margin-bottom: 10px; display: block;"></i>
                        No sites found for the selected status.
                    </td>
                </tr>
                <?php else: ?>
                    <?php foreach ($sites as $s): ?>
                    <tr style="border-bottom: 1px solid #f1f5f9;">
                        <td style="padding: 12px; font-weight: 700; color: #0369a1;"><?php echo htmlspecialchars($s['site_code']); ?></td>
                        <td style="padding: 12px; font-weight: 600; color: #0f172a;"><?php echo htmlspecialchars($s['name']); ?></td>
                        <td style="padding: 12px; color: #475569;"><?php echo htmlspecialchars($s['city']); ?></td>
                        <td style="padding: 12px; color: #475569;"><span style="background: #f1f5f9; padding: 4px 8px; border-radius: 4px; font-size: 0.8rem;"><?php echo htmlspecialchars($s['type']); ?></span></td>
                        <td style="padding: 12px; text-align: right; font-weight: 700; color: #1e293b;"><?php echo number_format($s['card_rate'], 2); ?></td>
                        <td style="padding: 12px; text-align: center;">
                            <?php 
                            $st = strtolower($s['status']);
                            $color = $st === 'available' ? '#10b981' : ($st === 'booked' ? '#f59e0b' : '#ef4444');
                            $bg = $st === 'available' ? '#d1fae5' : ($st === 'booked' ? '#fef3c7' : '#fee2e2');
                            ?>
                            <span style="background: <?php echo $bg; ?>; color: <?php echo $color; ?>; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 700; text-transform: uppercase;">
                                <?php echo htmlspecialchars($s['status']); ?>
                            </span>
                            <?php if ($st === 'booked'): ?>
                            <div style="margin-top: 6px; font-size: 0.75rem; color: #475569; font-weight: 600;">
                                <?php echo htmlspecialchars($s['current_client']); ?><br>
                                <span style="color: #b45309;">Till <?php echo date('d M Y', strtotime($s['current_end_date'])); ?></span>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

</div>

<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
