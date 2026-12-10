<?php
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';

// The CSV export exits before header.php, so authenticate here
checkAuth();
requirePermission('inventory', 'view');

$id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if (!$id) {
    die("Site ID is required.");
}

$from_date = isset($_GET['from_date']) ? $_GET['from_date'] : '';
$to_date = isset($_GET['to_date']) ? $_GET['to_date'] : '';
$export = isset($_GET['export']) ? $_GET['export'] : '';

// Fetch Site Details
$stmt = $pdo->prepare("SELECT s.*, p.name as vendor_name FROM sites s LEFT JOIN partners p ON s.vendor_id = p.id WHERE s.id = ?");
$stmt->execute([$id]);
$site = $stmt->fetch();

if (!$site) {
    die("Site not found.");
}

$sqft = $site['width'] * $site['height'];

// Site photos (primary first); old sites may only have sites.image_url
$sitePhotos = [];
$stPh = $pdo->prepare("SELECT filename FROM site_images WHERE site_id = ? AND filename IS NOT NULL AND filename <> '' ORDER BY is_primary DESC, id DESC");
$stPh->execute([$id]);
foreach ($stPh->fetchAll(PDO::FETCH_COLUMN) as $fn) {
    if (is_file(__DIR__ . '/../../uploads/sites/' . basename($fn))) $sitePhotos[] = BASE_URL . 'uploads/sites/' . rawurlencode(basename($fn));
}
if (!$sitePhotos && !empty($site['image_url']) && !preg_match('#^(javascript|data):#i', $site['image_url'])) {
    $sitePhotos[] = preg_match('#^https?://#i', $site['image_url']) ? $site['image_url'] : BASE_URL . ltrim($site['image_url'], '/');
}

/**
 * Keep only the days of each row's booking period (start_date..end_date) that fall inside the selected range, and
 * scale its money columns by those days (e.g. 45-day booking, 15 days in the range = 1/3 of the amount).
 * Rows without a period are kept when their $dateCol is inside the range. No range = rows unchanged.
 * The full period and amount stay in full_start / full_end / full_<col>.
 */
function sfClipToRange(array $rows, $from, $to, array $moneyCols, $dateCol) {
    if (!$from || !$to) return $rows;
    $out = [];
    foreach ($rows as $r) {
        $s = (!empty($r['start_date']) && $r['start_date'] !== '0000-00-00') ? $r['start_date'] : null;
        $e = (!empty($r['end_date']) && $r['end_date'] !== '0000-00-00') ? $r['end_date'] : null;
        if (!$s || !$e || $e < $s) {
            $d = substr((string)$r[$dateCol], 0, 10);
            if ($d >= $from && $d <= $to) $out[] = $r;
            continue;
        }
        $cs = max($s, $from); $ce = min($e, $to);
        if ($cs > $ce) continue; // period entirely outside the range
        $days = (strtotime($e) - strtotime($s)) / 86400 + 1;
        $in = (strtotime($ce) - strtotime($cs)) / 86400 + 1;
        $r['full_start'] = $s; $r['full_end'] = $e; $r['partial'] = $in < $days;
        foreach ($moneyCols as $c) { $r['full_' . $c] = $r[$c]; $r[$c] = round((float)$r[$c] * $in / $days, 2); }
        $r['start_date'] = $cs; $r['end_date'] = $ce;
        $out[] = $r;
    }
    return $out;
}

// Quick ranges: this month, this financial year (Apr-Mar), last financial year
$fyStartYear = (int)date('n') >= 4 ? (int)date('Y') : (int)date('Y') - 1;
$sfPresets = [
    'This Month' => [date('Y-m-01'), date('Y-m-t')],
    'This FY'    => [$fyStartYear . '-04-01', ($fyStartYear + 1) . '-03-31'],
    'Last FY'    => [($fyStartYear - 1) . '-04-01', $fyStartYear . '-03-31'],
];

$date_condition_b = "";
$date_condition_po = "";
$date_condition_vpr = "";
$params_b = [$id];
$params_po = [$id];
$params_vpr = [$id];

if ($from_date && $to_date) {
    $date_condition_b = " AND DATE(b.created_at) BETWEEN ? AND ?";
    $date_condition_po = " AND DATE(po.created_at) BETWEEN ? AND ?";
    $date_condition_vpr = " AND DATE(vpr.created_at) BETWEEN ? AND ?";
    $params_b[] = $from_date; $params_b[] = $to_date;
    $params_po[] = $from_date; $params_po[] = $to_date;
    $params_vpr[] = $from_date; $params_vpr[] = $to_date;
}

// 1. Revenue: invoice base amount only — the site's lines on bookings with an approved tax invoice / quotation,
//    dated by the invoice date (GST not included; bookings not yet invoiced are left out)
$stmtRev = $pdo->prepare("
    SELECT b.id as booking_id, bi.amount, bi.purchase_amount, bi.start_date, bi.end_date, c.name as client_name,
           COALESCE(i.invoice_date, DATE(i.created_at)) as created_at, i.invoice_number
    FROM booking_items bi
    JOIN bookings b ON bi.booking_id = b.id
    JOIN partners c ON b.client_id = c.id
    JOIN invoices i ON i.booking_id = b.id AND i.type = 'tax' AND i.approval_status = 'approved'
    WHERE bi.site_id = ?
    ORDER BY bi.start_date DESC, COALESCE(i.invoice_date, i.created_at) DESC
");
$stmtRev->execute([$id]);
$invoices = sfClipToRange($stmtRev->fetchAll(), $from_date, $to_date, ['amount', 'purchase_amount'], 'created_at');

$total_revenue = 0;
$total_booking_costs = 0;
foreach ($invoices as $inv) {
    $total_revenue += floatval($inv['amount']);
    $total_booking_costs += floatval($inv['purchase_amount']);
}

// 2. Fetch Expenses (Vendor POs): only once the vendor's tax invoice is approved, valued as per that invoice
include_once __DIR__ . '/../../includes/site_profit_functions.php';
$stmtExp = $pdo->prepare("
    SELECT po.id as po_id, po.po_number, pi.cost, pi.start_date, pi.end_date, v.name as vendor_name, po.created_at, po.vendor_invoice_no
    FROM " . siteCostPoLinesSql() . "
    JOIN purchase_orders po ON pi.po_id = po.id
    JOIN partners v ON po.vendor_id = v.id
    WHERE pi.site_id = ?
    ORDER BY pi.start_date DESC, po.created_at DESC
");
$stmtExp->execute([$id]);
$pos = sfClipToRange($stmtExp->fetchAll(), $from_date, $to_date, ['cost'], 'created_at');

// Only POs count as expenses — booking purchase cost rows are excluded
$total_expenses = 0;
foreach ($pos as $po) {
    $total_expenses += floatval($po['cost']);
}

// 2b. Booking purchase amounts are not counted: only co-vendor POs are the vendor cost
$bookingCostRows = [];

// 3. Fetch Printing POs (Printing Expenses)
$stmtPrint = $pdo->prepare("
    SELECT vpr.po_number, vpr.rate_per_sqft, vpr.media_type, vpr.created_at, p.name as vendor_name
    FROM vendor_printing_rates vpr
    JOIN partners p ON vpr.vendor_id = p.id
    WHERE vpr.site_id = ? $date_condition_vpr
      AND " . siteCostPrintingWhere() . "
    ORDER BY vpr.created_at DESC
");
$stmtPrint->execute($params_vpr);
$printing_pos = $stmtPrint->fetchAll();

foreach ($printing_pos as $ppo) {
    $cost = floatval($ppo['rate_per_sqft']) * $sqft;
    $total_expenses += $cost;
}

// 4. Landlord rent of self (HA) sites: rent spread over its period, only the days inside the selected range
// (no range = rent accrued up to today)
include_once __DIR__ . '/../../includes/landlord_functions.php';
$landlordRent = ['total' => 0, 'rows' => []];
if ($site['owner_type'] === 'HA') {
    $landlordRent = landlordRentForPeriod($pdo, ll_date($from_date), ll_date($to_date), $id);
    $total_expenses += $landlordRent['total'];
}

// 5. Flex mounting labour (approved Flex Mounting Register trips: labour + share of food/travel/misc), only the part whose payment admin has approved
include_once __DIR__ . '/../../includes/mounting_functions.php';
$mountingRows = [];
try {
    $mountingRows = getSiteMountingExpenses($pdo, $id, ll_date($from_date), ll_date($to_date));
} catch (PDOException $e) {
    $mountingRows = []; // tables not migrated yet
}
foreach ($mountingRows as $mr) {
    $total_expenses += floatval($mr['total_cost']);
}

$profit = $total_revenue - $total_expenses;
$margin = $total_revenue > 0 ? ($profit / $total_revenue) * 100 : 0;

// Export Logic
if ($export === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Site_Financials_' . $site['site_code'] . '_' . date('Ymd') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Site:', $site['name'], $site['site_code']]);
    fputcsv($output, ['Total Revenue (Rs):', number_format($total_revenue, 2), 'Total Expenses (Rs):', number_format($total_expenses, 2), 'Net Profit (Rs):', number_format($profit, 2)]);
    fputcsv($output, []);
    
    fputcsv($output, ['Date', 'Reference', 'Type', 'Partner', 'Details', 'Credit (Revenue)', 'Debit (Expense)']);
    
    // Combine and sort by date
    $ledger = [];
    foreach ($invoices as $inv) {
        $ledger[] = [
            'date' => strtotime($inv['created_at']),
            'row' => [
                date('d-M-Y', strtotime($inv['created_at'])),
                $inv['invoice_number'] ?: 'INV-' . str_pad($inv['booking_id'], 4, '0', STR_PAD_LEFT),
                'Revenue',
                $inv['client_name'],
                'Period: ' . ((!empty($inv['start_date']) && $inv['start_date'] !== '0000-00-00') ? date('d/m/y', strtotime($inv['start_date'])) : 'N/A') . ' - ' . ((!empty($inv['end_date']) && $inv['end_date'] !== '0000-00-00') ? date('d/m/y', strtotime($inv['end_date'])) : 'N/A'),
                number_format($inv['amount'], 2),
                ''
            ]
        ];
        // Direct booking cost rows intentionally excluded — only POs shown as expenses
    }
    foreach ($pos as $po) {
        $ledger[] = [
            'date' => strtotime($po['created_at']),
            'row' => [
                date('d-M-Y', strtotime($po['created_at'])),
                $po['po_number'],
                'Expense',
                $po['vendor_name'],
                'Asset Booking: ' . ((!empty($po['start_date']) && $po['start_date'] !== '0000-00-00') ? date('d/m/y', strtotime($po['start_date'])) : 'N/A') . ' - ' . ((!empty($po['end_date']) && $po['end_date'] !== '0000-00-00') ? date('d/m/y', strtotime($po['end_date'])) : 'N/A'),
                '',
                number_format($po['cost'], 2)
            ]
        ];
    }
    foreach ($printing_pos as $ppo) {
        $cost = floatval($ppo['rate_per_sqft']) * $sqft;
        $ledger[] = [
            'date' => strtotime($ppo['created_at']),
            'row' => [
                date('d-M-Y', strtotime($ppo['created_at'])),
                $ppo['po_number'],
                'Expense',
                $ppo['vendor_name'],
                'Printing & Mounting: ' . $ppo['media_type'],
                '',
                number_format($cost, 2)
            ]
        ];
    }
    
    foreach ($landlordRent['rows'] as $lr) {
        $ledger[] = [
            'date' => strtotime($lr['range_from']),
            'row' => [
                date('d-M-Y', strtotime($lr['range_from'])),
                $lr['agreement_no'],
                'Expense',
                $lr['landlord_name'],
                'Landlord Rent: ' . date('d/m/y', strtotime($lr['range_from'])) . ' - ' . date('d/m/y', strtotime($lr['range_to'])),
                '',
                number_format($lr['share'], 2)
            ]
        ];
    }

    foreach ($mountingRows as $mr) {
        $ledger[] = [
            'date' => strtotime($mr['trip_date']),
            'row' => [
                date('d-M-Y', strtotime($mr['trip_date'])),
                $mr['trip_number'],
                'Expense',
                $mr['contractor_name'],
                'Flex Mounting: ' . $mr['sqft'] . ' sqft labour ' . number_format($mr['labour_amount'], 2) . ' + food/travel/misc ' . number_format($mr['overhead_share'], 2),
                '',
                number_format($mr['total_cost'], 2)
            ]
        ];
    }

    usort($ledger, function($a, $b) { return $b['date'] - $a['date']; });
    foreach ($ledger as $l) {
        fputcsv($output, $l['row']);
    }
    
    fclose($output);
    exit;
}

$activePage = 'sites';
$pageTitle = 'Site Financials (P&L)';
include_once __DIR__ . '/../../includes/header.php';
?>

<div style="max-width: 1200px; margin: 0 auto; padding-bottom: 2rem;">
    <!-- Top Action Bar -->
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; background: #fff; padding: 0.75rem 1rem; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.02); border: 1px solid #e2e8f0;">
        <div style="display: flex; align-items: center; gap: 1rem;">
            <a href="sites.php" class="btn btn-secondary" style="background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; padding: 0.35rem 0.75rem; font-size: 0.85rem;"><i class="fas fa-arrow-left"></i> Back</a>
            <h1 style="margin: 0; font-size: 1.1rem; font-weight: 800; color: #1e293b; display: flex; align-items: center; gap: 0.5rem;"><i class="fas fa-chart-line" style="color: #0d9488;"></i> Site Financials</h1>
        </div>
        
        <form method="GET" action="site_financials.php" style="display: flex; align-items: center; gap: 0.5rem; margin: 0;">
            <input type="hidden" name="id" value="<?php echo $id; ?>">
            <div style="display: flex; align-items: center; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 2px 4px;">
                <input type="date" name="from_date" value="<?php echo htmlspecialchars($from_date); ?>" style="border: none; background: transparent; padding: 0.25rem; font-size: 0.75rem; font-weight: 600; outline: none; color: #475569;">
                <span style="color: #cbd5e1; font-size: 0.75rem;">to</span>
                <input type="date" name="to_date" value="<?php echo htmlspecialchars($to_date); ?>" style="border: none; background: transparent; padding: 0.25rem; font-size: 0.75rem; font-weight: 600; outline: none; color: #475569;">
            </div>
            <button type="submit" class="btn btn-primary" style="padding: 0.35rem 0.75rem; border-radius: 6px; font-weight: 700; font-size: 0.8rem;"><i class="fas fa-filter"></i> Apply</button>
            <?php foreach ($sfPresets as $lbl => [$pf, $pt]): $on = ($from_date === $pf && $to_date === $pt); ?>
                <a href="site_financials.php?id=<?php echo $id; ?>&from_date=<?php echo $pf; ?>&to_date=<?php echo $pt; ?>" style="font-size: 0.7rem; font-weight: 700; padding: 0.3rem 0.5rem; border-radius: 6px; text-decoration: none; border: 1px solid <?php echo $on ? '#0d9488' : '#cbd5e1'; ?>; background: <?php echo $on ? '#ccfbf1' : '#fff'; ?>; color: #0f766e;"><?php echo $lbl; ?></a>
            <?php endforeach; ?>
            <?php if ($from_date || $to_date): ?><a href="site_financials.php?id=<?php echo $id; ?>" style="font-size: 0.7rem; color: #64748b;">All time</a><?php endif; ?>
            <a href="site_financials.php?id=<?php echo $id; ?>&from_date=<?php echo urlencode($from_date); ?>&to_date=<?php echo urlencode($to_date); ?>&export=csv" class="btn" style="background: #10b981; color: white; border: none; padding: 0.35rem 0.75rem; border-radius: 6px; font-weight: 700; text-decoration: none; font-size: 0.8rem;"><i class="fas fa-file-csv"></i> Export CSV</a>
        </form>
    </div>

    <!-- Stunning Hero Card -->
    <div style="background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); border-radius: 8px; padding: 1rem 1.25rem; color: white; margin-bottom: 1rem; position: relative; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1);">
        <div style="position: absolute; top: -50px; right: -50px; width: 200px; height: 200px; background: radial-gradient(circle, rgba(13,148,136,0.3) 0%, rgba(13,148,136,0) 70%); border-radius: 50%;"></div>
        <div style="position: absolute; bottom: -80px; left: 10%; width: 300px; height: 300px; background: radial-gradient(circle, rgba(59,130,246,0.15) 0%, rgba(59,130,246,0) 70%); border-radius: 50%;"></div>
        
        <div style="position: relative; z-index: 10; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <div style="display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.3rem;">
                    <h2 style="margin: 0; font-size: 1.1rem; font-weight: 800; letter-spacing: -0.01em;"><?php echo htmlspecialchars($site['name']); ?></h2>
                    <span style="background: rgba(255,255,255,0.15); padding: 1px 6px; border-radius: 8px; font-size: 0.65rem; font-weight: 700; border: 1px solid rgba(255,255,255,0.2); backdrop-filter: blur(4px);"><?php echo $site['site_code']; ?></span>
                </div>
                <?php
                // Location text (when it says more than the site name), then city and district
                $hdrLoc = trim((string)($site['location'] ?? ''));
                $hdrCity = trim((string)($site['city'] ?? ''));
                $hdrDist = trim((string)($site['district'] ?? ''));
                $hdrParts = array_filter([
                    strcasecmp($hdrLoc, trim((string)$site['name'])) === 0 ? '' : $hdrLoc,
                    $hdrCity,
                    strcasecmp($hdrDist, $hdrCity) === 0 ? '' : ($hdrDist !== '' ? $hdrDist . ' (Dist.)' : ''),
                ]);
                ?>
                <div style="color: #cbd5e1; font-size: 0.75rem; display: flex; flex-wrap: wrap; gap: 0.35rem 1rem; font-weight: 600;">
                    <span style="display: flex; align-items: center; gap: 4px;"><i class="fas fa-map-marker-alt" style="color: #0ea5e9;"></i> <?php echo htmlspecialchars(implode(', ', $hdrParts) ?: '-'); ?></span>
                    <span style="display: flex; align-items: center; gap: 4px;"><i class="fas fa-expand" style="color: #8b5cf6;"></i> <?php echo $site['width']; ?>' x <?php echo $site['height']; ?>'</span>
                    <span style="display: flex; align-items: center; gap: 4px;"><i class="fas fa-tag" style="color: #f59e0b;"></i> <?php echo $site['type']; ?> (<?php echo $site['light_type']; ?>)</span>
                    <?php if($site['owner_type'] === 'TA' && $site['vendor_name']): ?>
                        <span style="display: flex; align-items: center; gap: 4px;"><i class="fas fa-handshake" style="color: #10b981;"></i> Co-vendor: <?php echo htmlspecialchars($site['vendor_name']); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            
            <div style="background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); padding: 0.5rem 1rem; border-radius: 8px; backdrop-filter: blur(10px); text-align: right; display: flex; align-items: center; gap: 1rem;">
                <div>
                    <div style="font-size: 0.6rem; text-transform: uppercase; letter-spacing: 0.05em; color: #94a3b8; font-weight: 800; margin-bottom: 0.1rem;">Net Profit / Loss</div>
                    <div style="font-size: 1.25rem; font-weight: 900; color: <?php echo $profit >= 0 ? '#10b981' : '#ef4444'; ?>; line-height: 1;">
                        ₹<?php echo number_format($profit, 2); ?>
                    </div>
                </div>
                <span style="background: <?php echo $profit >= 0 ? 'rgba(16,185,129,0.15)' : 'rgba(239,68,68,0.15)'; ?>; color: <?php echo $profit >= 0 ? '#34d399' : '#fca5a5'; ?>; padding: 2px 6px; border-radius: 8px; font-size: 0.65rem; font-weight: 700; border: 1px solid <?php echo $profit >= 0 ? 'rgba(16,185,129,0.3)' : 'rgba(239,68,68,0.3)'; ?>;">
                    <?php echo $profit >= 0 ? '+' : ''; ?><?php echo number_format($margin, 1); ?>% Margin
                </span>
                <span title="Profit ÷ cost (as on the dashboard Top 10)" style="background: rgba(148,163,184,0.15); color: #e2e8f0; padding: 2px 6px; border-radius: 8px; font-size: 0.65rem; font-weight: 700; border: 1px solid rgba(148,163,184,0.3);">
                    <?php echo $total_expenses > 0 ? number_format($profit / $total_expenses * 100, 1) . '% on cost' : 'No cost'; ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Site photographs: click to see large -->
    <?php if ($sitePhotos): ?>
    <div style="background: #fff; border-radius: 8px; border: 1px solid #e2e8f0; padding: 0.75rem; margin-bottom: 1rem; display: flex; gap: 0.75rem; align-items: stretch;">
        <img src="<?php echo htmlspecialchars($sitePhotos[0]); ?>" alt="Site photo" onclick="sfOpenPhoto(0)" style="height: 260px; max-width: 60%; object-fit: cover; border-radius: 6px; cursor: zoom-in; border: 1px solid #e2e8f0;">
        <div style="display: flex; flex-direction: column; justify-content: space-between; flex: 1; min-width: 0;">
            <div style="display: flex; flex-wrap: wrap; gap: 0.5rem; align-content: flex-start;">
                <?php foreach ($sitePhotos as $pi => $ph): if ($pi === 0) continue; ?>
                    <img src="<?php echo htmlspecialchars($ph); ?>" alt="Site photo <?php echo $pi + 1; ?>" onclick="sfOpenPhoto(<?php echo $pi; ?>)" style="height: 80px; width: 110px; object-fit: cover; border-radius: 5px; cursor: zoom-in; border: 1px solid #e2e8f0;">
                <?php endforeach; ?>
            </div>
            <div style="font-size: 0.72rem; color: #64748b;"><i class="fas fa-search-plus"></i> <?php echo count($sitePhotos); ?> photo<?php echo count($sitePhotos) > 1 ? 's' : ''; ?> · click a photo to see it large</div>
        </div>
    </div>
    <div id="sfPhotoBox" onclick="if (event.target === this) sfClosePhoto()" style="display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.92); z-index: 10000; align-items: center; justify-content: center;">
        <img id="sfPhotoImg" src="" alt="Site photo" style="max-width: 92vw; max-height: 88vh; border-radius: 6px; box-shadow: 0 10px 40px rgba(0,0,0,.5);">
        <button type="button" onclick="sfClosePhoto()" title="Close" style="position: absolute; top: 16px; right: 22px; background: none; border: none; color: #fff; font-size: 2rem; cursor: pointer;">&times;</button>
        <?php if (count($sitePhotos) > 1): ?>
        <button type="button" onclick="sfStepPhoto(-1)" title="Previous" style="position: absolute; left: 18px; background: rgba(255,255,255,.15); border: none; color: #fff; font-size: 1.6rem; width: 46px; height: 46px; border-radius: 50%; cursor: pointer;">&#8249;</button>
        <button type="button" onclick="sfStepPhoto(1)" title="Next" style="position: absolute; right: 18px; background: rgba(255,255,255,.15); border: none; color: #fff; font-size: 1.6rem; width: 46px; height: 46px; border-radius: 50%; cursor: pointer;">&#8250;</button>
        <?php endif; ?>
        <div id="sfPhotoCount" style="position: absolute; bottom: 16px; color: #e2e8f0; font-size: 0.8rem;"></div>
    </div>
    <script>
    const SF_PHOTOS = <?php echo json_encode($sitePhotos, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES); ?>;
    let sfPhotoIdx = 0;
    function sfShowPhoto() {
        document.getElementById('sfPhotoImg').src = SF_PHOTOS[sfPhotoIdx];
        document.getElementById('sfPhotoCount').textContent = SF_PHOTOS.length > 1 ? (sfPhotoIdx + 1) + ' / ' + SF_PHOTOS.length : '';
    }
    function sfOpenPhoto(i) { sfPhotoIdx = i; sfShowPhoto(); document.getElementById('sfPhotoBox').style.display = 'flex'; }
    function sfClosePhoto() { document.getElementById('sfPhotoBox').style.display = 'none'; }
    function sfStepPhoto(d) { sfPhotoIdx = (sfPhotoIdx + d + SF_PHOTOS.length) % SF_PHOTOS.length; sfShowPhoto(); }
    document.addEventListener('keydown', e => {
        if (document.getElementById('sfPhotoBox').style.display !== 'flex') return;
        if (e.key === 'Escape') sfClosePhoto(); else if (e.key === 'ArrowRight') sfStepPhoto(1); else if (e.key === 'ArrowLeft') sfStepPhoto(-1);
    });
    </script>
    <?php endif; ?>

    <!-- Income & Expense Overview Cards -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
        <div style="background: #fff; border-radius: 8px; padding: 0.75rem 1rem; border: 1px solid #e2e8f0; box-shadow: 0 2px 4px rgba(0,0,0,0.02); display: flex; align-items: center; justify-content: space-between; border-left: 3px solid #10b981;">
            <div>
                <div style="color: #64748b; font-size: 0.65rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 0.15rem; display: flex; align-items: center; gap: 0.35rem;"><i class="fas fa-arrow-down" style="color: #10b981; background: #d1fae5; padding: 2px; border-radius: 50%; font-size: 0.55rem;"></i> Total Revenue</div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #1e293b;">₹<?php echo number_format($total_revenue, 2); ?></div>
            </div>
            <div style="background: #f8fafc; padding: 0.5rem; border-radius: 50%; border: 1px solid #f1f5f9;">
                <i class="fas fa-file-invoice-dollar" style="font-size: 1rem; color: #10b981;"></i>
            </div>
        </div>
        
        <div style="background: #fff; border-radius: 8px; padding: 0.75rem 1rem; border: 1px solid #e2e8f0; box-shadow: 0 2px 4px rgba(0,0,0,0.02); display: flex; align-items: center; justify-content: space-between; border-left: 3px solid #ef4444;">
            <div>
                <div style="color: #64748b; font-size: 0.65rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 0.15rem; display: flex; align-items: center; gap: 0.35rem;"><i class="fas fa-arrow-up" style="color: #ef4444; background: #fee2e2; padding: 2px; border-radius: 50%; font-size: 0.55rem;"></i> Total Expenses</div>
                <div style="font-size: 1.15rem; font-weight: 900; color: #1e293b;">₹<?php echo number_format($total_expenses, 2); ?></div>
            </div>
            <div style="background: #f8fafc; padding: 0.5rem; border-radius: 50%; border: 1px solid #f1f5f9;">
                <i class="fas fa-shopping-cart" style="font-size: 1rem; color: #ef4444;"></i>
            </div>
        </div>
    </div>

    <!-- Detailed Ledger Tables -->
    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem;">
        
        <!-- Revenue Table -->
        <div class="card" style="padding: 0; overflow: hidden; border-radius: 8px; border: 1px solid #e2e8f0; box-shadow: 0 2px 4px rgba(0,0,0,0.02); margin: 0;">
            <div style="background: #f8fafc; padding: 0.65rem 1rem; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0; font-size: 0.85rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 0.5rem;"><i class="fas fa-file-invoice" style="color: #10b981;"></i> Revenue</h3>
                <span style="background: #d1fae5; color: #065f46; font-size: 0.6rem; font-weight: 700; padding: 2px 6px; border-radius: 8px;"><?php echo count($invoices); ?> Inv</span>
            </div>
            <div style="padding: 0.75rem; max-height: 350px; overflow-y: auto;">
                <?php if (empty($invoices)): ?>
                    <div style="background: #f1f5f9; padding: 1.5rem; text-align: center; border-radius: 6px; border: 1px dashed #cbd5e1; color: #64748b; font-size: 0.75rem; font-weight: 600;">No revenue recorded.</div>
                <?php else: ?>
                    <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.35rem;">
                        <thead>
                            <tr>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: left; border-bottom: 1px solid #e2e8f0;">Ref & Date</th>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: left; border-bottom: 1px solid #e2e8f0;">Client</th>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: right; border-bottom: 1px solid #e2e8f0;">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($invoices as $inv): ?>
                                <tr style="background: #f8fafc; transition: all 0.2s;" onmouseover="this.style.background='#f1f5f9';" onmouseout="this.style.background='#f8fafc';">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #f1f5f9; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;"><?php echo htmlspecialchars($inv['invoice_number'] ?: 'INV-' . str_pad($inv['booking_id'], 4, '0', STR_PAD_LEFT)); ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($inv['created_at'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #f1f5f9; border-bottom: 1px solid #f1f5f9;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;"><?php echo htmlspecialchars($inv['client_name']); ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><i class="far fa-calendar-alt"></i> <?php 
                                            $sD = (!empty($inv['start_date']) && $inv['start_date'] !== '0000-00-00') ? date('d/m/y', strtotime($inv['start_date'])) : 'N/A';
                                            $eD = (!empty($inv['end_date']) && $inv['end_date'] !== '0000-00-00') ? date('d/m/y', strtotime($inv['end_date'])) : 'N/A';
                                            echo "$sD - $eD";
                                        ?></div>
                                        <?php if (!empty($inv['partial'])): ?><div style="font-size: 0.6rem; color: #94a3b8;">Part of <?php echo date('d/m/y', strtotime($inv['full_start'])) . ' - ' . date('d/m/y', strtotime($inv['full_end'])); ?> (₹<?php echo number_format($inv['full_amount'], 2); ?>)</div><?php endif; ?>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #f1f5f9; border-left: none;">
                                        <div style="font-weight: 800; color: #10b981; font-size: 0.85rem;">₹<?php echo number_format($inv['amount'], 2); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>

        <!-- Expenses Table -->
        <div class="card" style="padding: 0; overflow: hidden; border-radius: 8px; border: 1px solid #e2e8f0; box-shadow: 0 2px 4px rgba(0,0,0,0.02); margin: 0;">
            <div style="background: #f8fafc; padding: 0.65rem 1rem; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0; font-size: 0.85rem; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 0.5rem;"><i class="fas fa-shopping-cart" style="color: #ef4444;"></i> Expenses</h3>
                <span style="background: #fee2e2; color: #991b1b; font-size: 0.6rem; font-weight: 700; padding: 2px 6px; border-radius: 8px;"><?php echo count($pos) + count($printing_pos); ?> POs<?php echo $bookingCostRows ? ' · ' . count($bookingCostRows) . ' No-PO cost' : ''; ?><?php echo $landlordRent['rows'] ? ' · ' . count($landlordRent['rows']) . ' Rent' : ''; ?><?php echo $mountingRows ? ' · ' . count($mountingRows) . ' Mounting' : ''; ?></span>
            </div>
            <div style="padding: 0.75rem; max-height: 350px; overflow-y: auto;">
                <?php if (empty($pos) && empty($bookingCostRows) && empty($printing_pos) && empty($landlordRent['rows']) && empty($mountingRows)): ?>
                    <div style="background: #f1f5f9; padding: 1.5rem; text-align: center; border-radius: 6px; border: 1px dashed #cbd5e1; color: #64748b; font-size: 0.75rem; font-weight: 600;">No expenses recorded.</div>
                <?php else: ?>
                    <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.35rem;">
                        <thead>
                            <tr>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: left; border-bottom: 1px solid #e2e8f0;">Ref & Date</th>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: left; border-bottom: 1px solid #e2e8f0;">Vendor & Details</th>
                                <th style="padding: 0 0.75rem 0.35rem; font-size: 0.65rem; font-weight: 700; color: #94a3b8; text-transform: uppercase; text-align: right; border-bottom: 1px solid #e2e8f0;">Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Asset POs only - booking direct costs are excluded -->
                            
                            <!-- Asset POs -->
                            <?php foreach ($pos as $po): ?>
                                <tr style="background: #fef2f2; transition: all 0.2s;" onmouseover="this.style.background='#fee2e2';" onmouseout="this.style.background='#fef2f2';">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #fff1f2; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;"><?php echo htmlspecialchars($po['po_number']); ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($po['created_at'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #fff1f2; border-bottom: 1px solid #fff1f2;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;"><?php echo htmlspecialchars($po['vendor_name']); ?></div>
                                        <div style="font-size: 0.6rem; color: #ef4444; font-weight: 700; text-transform: uppercase; margin-bottom: 2px;">Asset Booking</div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><i class="far fa-calendar-alt"></i> <?php 
                                            $sD = (!empty($po['start_date']) && $po['start_date'] !== '0000-00-00') ? date('d/m/y', strtotime($po['start_date'])) : 'N/A';
                                            $eD = (!empty($po['end_date']) && $po['end_date'] !== '0000-00-00') ? date('d/m/y', strtotime($po['end_date'])) : 'N/A';
                                            echo "$sD - $eD";
                                        ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #fff1f2; border-left: none;">
                                        <div style="font-weight: 800; color: #ef4444; font-size: 0.85rem;">₹<?php echo number_format($po['cost'], 2); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            
                            <!-- TA bookings with no vendor PO yet: purchase amount from the booking -->
                            <?php foreach ($bookingCostRows as $bc): ?>
                                <tr style="background: #fff1f2;">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #ffe4e6; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;">Booking #<?php echo (int)$bc['booking_id']; ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($bc['created_at'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #ffe4e6; border-bottom: 1px solid #ffe4e6;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;"><?php echo htmlspecialchars($bc['client_name']); ?></div>
                                        <div style="font-size: 0.6rem; color: #be123c; font-weight: 700; text-transform: uppercase; margin-bottom: 2px;">Booking cost · No PO yet</div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><i class="far fa-calendar-alt"></i> <?php
                                            echo (!empty($bc['start_date']) && $bc['start_date'] !== '0000-00-00' ? date('d/m/y', strtotime($bc['start_date'])) : 'N/A') . ' - '
                                               . (!empty($bc['end_date']) && $bc['end_date'] !== '0000-00-00' ? date('d/m/y', strtotime($bc['end_date'])) : 'N/A');
                                        ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #ffe4e6; border-left: none;">
                                        <div style="font-weight: 800; color: #ef4444; font-size: 0.85rem;">₹<?php echo number_format($bc['amount'], 2); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <!-- Printing POs -->
                            <?php foreach ($printing_pos as $ppo): 
                                $print_cost = floatval($ppo['rate_per_sqft']) * $sqft;
                            ?>
                                <tr style="background: #fffbeb; transition: all 0.2s;" onmouseover="this.style.background='#fef3c7';" onmouseout="this.style.background='#fffbeb';">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #fffbeb; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;"><?php echo htmlspecialchars($ppo['po_number']); ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($ppo['created_at'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #fffbeb; border-bottom: 1px solid #fffbeb;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;"><?php echo htmlspecialchars($ppo['vendor_name']); ?></div>
                                        <div style="font-size: 0.6rem; color: #d97706; font-weight: 700; text-transform: uppercase; margin-bottom: 2px;">Print & Mount</div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo htmlspecialchars($ppo['media_type']); ?> @ ₹<?php echo $ppo['rate_per_sqft']; ?>/sq</div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #fffbeb; border-left: none;">
                                        <div style="font-weight: 800; color: #ef4444; font-size: 0.85rem;">₹<?php echo number_format($print_cost, 2); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <!-- Landlord rent (self sites), pro rata for the selected period -->
                            <?php foreach ($landlordRent['rows'] as $lr): ?>
                                <tr style="background: #f5f3ff;">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #ede9fe; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;"><?php echo htmlspecialchars($lr['agreement_no']); ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($lr['range_from'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #ede9fe; border-bottom: 1px solid #ede9fe;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;">
                                            <a href="../landlords/view.php?id=<?php echo (int)$lr['landlord_id']; ?>" style="color: inherit;"><?php echo htmlspecialchars($lr['landlord_name']); ?></a></div>
                                        <div style="font-size: 0.6rem; color: #7c3aed; font-weight: 700; text-transform: uppercase; margin-bottom: 2px;">Landlord Rent</div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><i class="far fa-calendar-alt"></i>
                                            <?php echo date('d/m/y', strtotime($lr['range_from'])) . ' - ' . date('d/m/y', strtotime($lr['range_to'])); ?>
                                            <?php if ($lr['range_from'] !== $lr['period_from'] || $lr['range_to'] !== $lr['period_to']): ?>
                                                <span title="Share of ₹<?php echo number_format($lr['amount'], 2); ?> for <?php echo date('d/m/y', strtotime($lr['period_from'])) . ' - ' . date('d/m/y', strtotime($lr['period_to'])); ?>">(part of period)</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #ede9fe; border-left: none;">
                                        <div style="font-weight: 800; color: #ef4444; font-size: 0.85rem;">₹<?php echo number_format($lr['share'], 2); ?></div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>

                            <!-- Flex mounting labour (approved Flex Mounting Register trips) -->
                            <?php foreach ($mountingRows as $mr): ?>
                                <tr style="background: #ecfeff;">
                                    <td style="padding: 0.65rem 0.75rem; border-top-left-radius: 6px; border-bottom-left-radius: 6px; border: 1px solid #cffafe; border-right: none;">
                                        <div style="font-weight: 700; color: #0f172a; font-size: 0.8rem;"><a href="../operations/flex_mounting.php?view=<?php echo (int)$mr['trip_id']; ?>" style="color: inherit;"><?php echo htmlspecialchars($mr['trip_number']); ?></a></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo date('M d, y', strtotime($mr['trip_date'])); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; border-top: 1px solid #cffafe; border-bottom: 1px solid #cffafe;">
                                        <div style="font-size: 0.75rem; font-weight: 600; color: #334155; line-height: 1.2; margin-bottom: 2px;"><?php echo htmlspecialchars($mr['contractor_name']); ?></div>
                                        <div style="font-size: 0.6rem; color: #0891b2; font-weight: 700; text-transform: uppercase; margin-bottom: 2px;">Flex Mounting<?php echo ['paid' => ' · Paid', 'partial' => ' · Part paid'][$mr['payment_status']] ?? ' · Unpaid'; ?></div>
                                        <div style="font-size: 0.65rem; color: #64748b;"><?php echo rtrim(rtrim(number_format($mr['sqft'], 2), '0'), '.'); ?> sqft · labour ₹<?php echo number_format($mr['labour_amount'], 2); ?> + food/travel/misc ₹<?php echo number_format($mr['overhead_share'], 2); ?></div>
                                    </td>
                                    <td style="padding: 0.65rem 0.75rem; text-align: right; border-top-right-radius: 6px; border-bottom-right-radius: 6px; border: 1px solid #cffafe; border-left: none;">
                                        <div style="font-weight: 800; color: #ef4444; font-size: 0.85rem;">₹<?php echo number_format($mr['total_cost'], 2); ?></div><?php if (abs($mr['entry_cost'] - $mr['total_cost']) > 0.009): ?><div style="font-size: 0.6rem; color: #64748b;">paid part of ₹<?php echo number_format($mr['entry_cost'], 2); ?></div><?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php include_once __DIR__ . '/../../includes/footer.php'; ?>
