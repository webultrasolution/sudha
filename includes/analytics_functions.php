<?php
/**
 * Shared Analytical Helper Functions for Advanced Dashboard & Analytics Module.
 * Parameterized queries only, compatible with existing codebase structure.
 */

// Cache Helpers
if (!function_exists('getCache')) {
    function getCache($pdo, $key, $entityId) {
        try {
            $stmt = $pdo->prepare("SELECT data FROM analytics_cache WHERE cache_key = ? AND (entity_id = ? OR (entity_id IS NULL AND ? IS NULL)) AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)");
            $stmt->execute([$key, $entityId, $entityId]);
            $res = $stmt->fetchColumn();
            return $res ? json_decode($res, true) : null;
        } catch (Exception $e) {
            return null; // Gracefully degrade if table doesn't exist yet
        }
    }
}

if (!function_exists('setCache')) {
    function setCache($pdo, $key, $entityId, $data, $expirySeconds = 900) {
        try {
            $expires = date('Y-m-d H:i:s', time() + $expirySeconds);
            $jsonData = json_encode($data);
            $stmt = $pdo->prepare("INSERT INTO analytics_cache (cache_key, entity_id, data, expires_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = ?, expires_at = ?");
            $stmt->execute([$key, $entityId, $jsonData, $expires, $jsonData, $expires]);
        } catch (Exception $e) {
            // Gracefully degrade
        }
    }
}

// 1. Executive Dashboard KPI Summaries
function getRevenueSummary($pdo, $from, $to, $entityId = null) {
    $cacheKey = "rev_sum_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    // Revenue, Cost, Profit
    $query = "
        SELECT
          COALESCE(SUM(bi.amount), 0)                                                            AS revenue,
          COALESCE(SUM(bi.purchase_amount + CAST(bi.printing_amount AS DECIMAL(15,2))), 0)       AS cost,
          COALESCE(SUM(bi.amount - (bi.purchase_amount + CAST(bi.printing_amount AS DECIMAL(15,2)))), 0) AS profit
        FROM invoices i
        JOIN booking_items bi ON i.booking_id = bi.booking_id
        WHERE i.type = 'tax' AND i.approval_status = 'approved'
          AND COALESCE(i.invoice_date, DATE(i.created_at)) BETWEEN ? AND ?
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND i.entity_id = ?";
        $params[] = $entityId;
    }
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $fin = $stmt->fetch(PDO::FETCH_ASSOC);

    $revenue = floatval($fin['revenue']);
    $cost = floatval($fin['cost']);
    $profit = floatval($fin['profit']);
    $margin = $revenue > 0 ? ($profit / $revenue) * 100 : 0;

    // Bookings count
    $bQuery = "
        SELECT COUNT(id) 
        FROM bookings 
        WHERE created_at BETWEEN ? AND ?
    ";
    $bParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $bQuery .= " AND entity_id = ?";
        $bParams[] = $entityId;
    }
    $bStmt = $pdo->prepare($bQuery);
    $bStmt->execute($bParams);
    $bookings = intval($bStmt->fetchColumn() ?: 0);

    // Clients count (joined via partners table)
    $cQuery = "
        SELECT COUNT(DISTINCT client_id) 
        FROM bookings 
        WHERE created_at BETWEEN ? AND ?
    ";
    $cParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $cQuery .= " AND entity_id = ?";
        $cParams[] = $entityId;
    }
    $cStmt = $pdo->prepare($cQuery);
    $cStmt->execute($cParams);
    $clients = intval($cStmt->fetchColumn() ?: 0);

    // Sites count
    $sQuery = "
        SELECT COUNT(DISTINCT bi.site_id) 
        FROM booking_items bi
        JOIN bookings b ON bi.booking_id = b.id
        WHERE b.created_at BETWEEN ? AND ?
    ";
    $sParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $sQuery .= " AND b.entity_id = ?";
        $sParams[] = $entityId;
    }
    $sStmt = $pdo->prepare($sQuery);
    $sStmt->execute($sParams);
    $sites = intval($sStmt->fetchColumn() ?: 0);

    $res = [
        'revenue' => $revenue,
        'cost' => $cost,
        'profit' => $profit,
        'margin' => $margin,
        'bookings' => $bookings,
        'clients' => $clients,
        'sites' => $sites
    ];
    setCache($pdo, $cacheKey, $entityId, $res);
    return $res;
}

// 2. Revenue trends grouped by granularity
function getRevenueByPeriod($pdo, $from, $to, $granularity, $entityId = null) {
    $cacheKey = "rev_period_" . ($entityId ?: 'all') . "_{$granularity}_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    switch ($granularity) {
        case 'daily':
            $periodExpr = "DATE_FORMAT(COALESCE(i.invoice_date, DATE(i.created_at)), '%Y-%m-%d')";
            break;
        case 'weekly':
            $periodExpr = "DATE_FORMAT(DATE_SUB(COALESCE(i.invoice_date, DATE(i.created_at)), INTERVAL WEEKDAY(COALESCE(i.invoice_date, DATE(i.created_at))) DAY), '%Y-%m-%d')";
            break;
        case 'monthly':
        default:
            $periodExpr = "DATE_FORMAT(COALESCE(i.invoice_date, DATE(i.created_at)), '%Y-%m')";
            break;
    }

    $query = "
        SELECT 
            $periodExpr as period,
            COALESCE(SUM(bi.amount), 0) as revenue,
            COALESCE(SUM(bi.purchase_amount + CAST(bi.printing_amount AS DECIMAL(15,2))), 0) as cost,
            COALESCE(SUM(bi.amount - (bi.purchase_amount + CAST(bi.printing_amount AS DECIMAL(15,2)))), 0) as profit
        FROM invoices i
        JOIN booking_items bi ON i.booking_id = bi.booking_id
        WHERE i.type = 'tax' AND i.approval_status = 'approved'
          AND COALESCE(i.invoice_date, DATE(i.created_at)) BETWEEN ? AND ?
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND i.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY period ORDER BY period ASC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $periods = [];
    foreach ($rows as $row) {
        $rev = floatval($row['revenue']);
        $cst = floatval($row['cost']);
        $prof = floatval($row['profit']);
        $marg = $rev > 0 ? ($prof / $rev) * 100 : 0;

        $periods[] = [
            'period' => $row['period'],
            'revenue' => $rev,
            'cost' => $cst,
            'profit' => $prof,
            'margin' => $marg
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $periods);
    return $periods;
}

// 3. Client revenue breakdown
function getClientRevenue($pdo, $from, $to, $entityId = null) {
    $cacheKey = "client_rev_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            p.id as client_id,
            p.name as client_name,
            COALESCE(SUM(bi.amount), 0) as revenue,
            COALESCE(SUM(bi.amount - (bi.purchase_amount + CAST(bi.printing_amount AS DECIMAL(15,2)))), 0) as profit,
            COUNT(DISTINCT b.id) as bookings_count
        FROM invoices i
        JOIN booking_items bi ON i.booking_id = bi.booking_id
        JOIN bookings b ON i.booking_id = b.id
        JOIN partners p ON b.client_id = p.id
        WHERE i.type = 'tax' AND i.approval_status = 'approved'
          AND COALESCE(i.invoice_date, DATE(i.created_at)) BETWEEN ? AND ?
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND i.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY p.id, p.name ORDER BY revenue DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $clients = [];
    foreach ($rows as $row) {
        $rev = floatval($row['revenue']);
        $prof = floatval($row['profit']);
        $marg = $rev > 0 ? ($prof / $rev) * 100 : 0;

        $clients[] = [
            'client_id' => $row['client_id'],
            'client_name' => $row['client_name'],
            'revenue' => $rev,
            'profit' => $prof,
            'margin' => $marg,
            'bookings' => intval($row['bookings_count'])
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $clients);
    return $clients;
}

// 4. Vendor profit breakdown
function getVendorProfit($pdo, $from, $to, $entityId = null) {
    $cacheKey = "vendor_profit_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            p.id as vendor_id,
            p.name as vendor_name,
            COALESCE(SUM(bi.amount), 0) as total_revenue,
            COALESCE(SUM(bi.amount - (COALESCE(bi.purchase_amount, 0) + COALESCE(CAST(bi.printing_amount AS DECIMAL(15,2)), 0) + COALESCE(bi.mounting_amount, 0))), 0) as total_profit
        FROM partners p
        JOIN sites s ON s.vendor_id = p.id
        JOIN booking_items bi ON bi.site_id = s.id
        JOIN bookings b ON bi.booking_id = b.id
        WHERE p.type = 'vendor' AND b.status != 'cancelled'
          AND b.created_at BETWEEN ? AND ?
    ";
    $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $query .= " AND b.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY p.id, p.name HAVING total_revenue > 0 ORDER BY total_profit DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $vendors = [];
    foreach ($rows as $row) {
        $rev = floatval($row['total_revenue']);
        $prof = floatval($row['total_profit']);
        $marg = $rev > 0 ? ($prof / $rev) * 100 : 0;

        $vendors[] = [
            'vendor_id' => $row['vendor_id'],
            'vendor_name' => $row['vendor_name'],
            'revenue' => $rev,
            'profit' => $prof,
            'margin' => $marg
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $vendors);
    return $vendors;
}

// 5. Site performance
function getSiteProfitability($pdo, $from, $to, $city = null, $entityId = null) {
    $cacheKey = "site_profit_" . ($entityId ?: 'all') . "_{$from}_{$to}_" . ($city ?: 'all');
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            s.id as site_id,
            s.site_code,
            s.name as site_name,
            s.city,
            COALESCE(SUM(bi.amount), 0) as revenue,
            COALESCE(SUM(bi.amount - (COALESCE(bi.purchase_amount, 0) + COALESCE(CAST(bi.printing_amount AS DECIMAL(15,2)), 0) + COALESCE(bi.mounting_amount, 0))), 0) as profit,
            COUNT(DISTINCT b.id) as bookings_count
        FROM sites s
        JOIN booking_items bi ON bi.site_id = s.id
        JOIN bookings b ON bi.booking_id = b.id
        WHERE b.status != 'cancelled'
          AND b.created_at BETWEEN ? AND ?
    ";
    $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($city) {
        $query .= " AND s.city = ?";
        $params[] = $city;
    }
    if ($entityId) {
        $query .= " AND b.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY s.id, s.site_code, s.name, s.city ORDER BY profit DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sites = [];
    foreach ($rows as $row) {
        $rev = floatval($row['revenue']);
        $prof = floatval($row['profit']);
        $marg = $rev > 0 ? ($prof / $rev) * 100 : 0;

        $sites[] = [
            'site_id' => $row['site_id'],
            'site_code' => $row['site_code'],
            'site_name' => $row['site_name'],
            'city' => $row['city'],
            'revenue' => $rev,
            'profit' => $prof,
            'margin' => $marg,
            'bookings' => intval($row['bookings_count'])
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $sites);
    return $sites;
}

// 6. City wise performance
function getCityPerformance($pdo, $from, $to, $entityId = null) {
    $cacheKey = "city_perf_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            s.city as city_name,
            COALESCE(SUM(bi.amount), 0) as revenue,
            COALESCE(SUM(bi.amount - (COALESCE(bi.purchase_amount, 0) + COALESCE(CAST(bi.printing_amount AS DECIMAL(15,2)), 0) + COALESCE(bi.mounting_amount, 0))), 0) as profit,
            COUNT(DISTINCT s.id) as sites_count,
            COUNT(DISTINCT b.id) as bookings_count
        FROM sites s
        JOIN booking_items bi ON bi.site_id = s.id
        JOIN bookings b ON bi.booking_id = b.id
        WHERE b.status != 'cancelled'
          AND b.created_at BETWEEN ? AND ?
    ";
    $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $query .= " AND b.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY s.city ORDER BY revenue DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $cities = [];
    foreach ($rows as $row) {
        $rev = floatval($row['revenue']);
        $prof = floatval($row['profit']);
        $marg = $rev > 0 ? ($prof / $rev) * 100 : 0;

        $cities[] = [
            'city_name' => $row['city_name'] ?: 'Unknown',
            'revenue' => $rev,
            'profit' => $prof,
            'margin' => $marg,
            'sites_count' => intval($row['sites_count']),
            'bookings' => intval($row['bookings_count'])
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $cities);
    return $cities;
}

// 7. Site occupancy heatmap matrix
function getOccupancyMatrix($pdo, $from, $to, $view, $entityId = null) {
    $cacheKey = "occupancy_rental_" . ($entityId ?: 'all') . "_{$view}_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $totalDays = max(1, (strtotime($to) - strtotime($from)) / 86400 + 1);

    $query = "
        SELECT 
            s.id as site_id,
            s.site_code,
            s.name as site_name,
            IF(b.id IS NULL, NULL, " . RENTAL_START . ") as start_date,
            IF(b.id IS NULL, NULL, " . RENTAL_END . ") as end_date
        FROM sites s
        LEFT JOIN booking_items bi ON bi.site_id = s.id
        LEFT JOIN bookings b ON bi.booking_id = b.id AND " . RENTAL_LINE_WHERE . "
          AND " . RENTAL_START . " <= ? AND " . RENTAL_END . " >= ?
    ";
    $params = [$to, $from];
    if ($entityId) {
        $query .= " AND b.entity_id = ?";
        $params[] = $entityId;
    }
    
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sites = [];
    foreach ($rows as $row) {
        $siteId = $row['site_id'];
        if (!$siteId) continue;
        if (!isset($sites[$siteId])) {
            $sites[$siteId] = [
                'site_id' => $siteId,
                'site_code' => $row['site_code'],
                'site_name' => $row['site_name'],
                'booked_days' => 0
            ];
        }
        if ($row['start_date'] && $row['end_date']) {
            $overlapStart = max(strtotime($from), strtotime($row['start_date']));
            $overlapEnd = min(strtotime($to), strtotime($row['end_date']));
            $overlapDays = max(0, ($overlapEnd - $overlapStart) / 86400 + 1);
            $sites[$siteId]['booked_days'] += $overlapDays;
        }
    }

    $matrix = [];
    foreach ($sites as $site) {
        $pct = min(100, round(($site['booked_days'] / $totalDays) * 100, 1));
        $matrix[] = [
            'site_id' => $site['site_id'],
            'site_code' => $site['site_code'],
            'site_name' => $site['site_name'],
            'occupancy_rate' => $pct,
            'booked_days' => $site['booked_days'],
            'total_days' => $totalDays
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $matrix);
    return $matrix;
}

// 8. Conversion Funnel
function getConversionFunnel($pdo, $from, $to, $userId = null, $entityId = null) {
    $cacheKey = "funnel_" . ($entityId ?: 'all') . "_{$from}_{$to}_" . ($userId ?: 'all');
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    // Proposals count
    $pQuery = "SELECT COUNT(id) FROM proposals WHERE created_at BETWEEN ? AND ?";
    $pParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($userId) {
        $pQuery .= " AND created_by = ?";
        $pParams[] = $userId;
    }
    if ($entityId) {
        $pQuery .= " AND entity_id = ?";
        $pParams[] = $entityId;
    }
    $pStmt = $pdo->prepare($pQuery);
    $pStmt->execute($pParams);
    $proposals = intval($pStmt->fetchColumn() ?: 0);

    // Bookings count
    $bQuery = "SELECT COUNT(id) FROM bookings WHERE created_at BETWEEN ? AND ?";
    $bParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($userId) {
        $bQuery .= " AND created_by = ?";
        $bParams[] = $userId;
    }
    if ($entityId) {
        $bQuery .= " AND entity_id = ?";
        $bParams[] = $entityId;
    }
    $bStmt = $pdo->prepare($bQuery);
    $bStmt->execute($bParams);
    $bookings = intval($bStmt->fetchColumn() ?: 0);

    // Invoices count
    $iQuery = "SELECT COUNT(id) FROM invoices WHERE created_at BETWEEN ? AND ?";
    $iParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $iQuery .= " AND entity_id = ?";
        $iParams[] = $entityId;
    }
    $iStmt = $pdo->prepare($iQuery);
    $iStmt->execute($iParams);
    $invoices = intval($iStmt->fetchColumn() ?: 0);

    // Payments count
    $payQuery = "SELECT COUNT(id) FROM payments WHERE type = 'receivable' AND created_at BETWEEN ? AND ?";
    $payParams = [$from . ' 00:00:00', $to . ' 23:59:59'];
    $payStmt = $pdo->prepare($payQuery);
    $payStmt->execute($payParams);
    $payments = intval($payStmt->fetchColumn() ?: 0);

    $res = [
        'proposals' => $proposals,
        'bookings' => $bookings,
        'invoices' => $invoices,
        'payments' => $payments
    ];
    setCache($pdo, $cacheKey, $entityId, $res);
    return $res;
}

// 9. Sales Team Performance
function getSalesPerformance($pdo, $from, $to, $entityId = null) {
    $cacheKey = "sales_perf_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            u.id as user_id,
            COALESCE(u.name, u.username) as user_name,
            COUNT(DISTINCT b.id) as bookings_count,
            COALESCE(SUM(bi.amount), 0) as revenue
        FROM users u
        LEFT JOIN bookings b ON b.created_by = u.id AND b.created_at BETWEEN ? AND ?
        LEFT JOIN booking_items bi ON bi.booking_id = b.id
        WHERE 1=1
    ";
    $params = [$from . ' 00:00:00', $to . ' 23:59:59'];
    if ($entityId) {
        $query .= " AND b.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY u.id, u.name, u.username HAVING bookings_count > 0 ORDER BY revenue DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    setCache($pdo, $cacheKey, $entityId, $rows);
    return $rows;
}

// 10. Campaign ROI
function getCampaignROI($pdo, $from, $to, $entityId = null) {
    $cacheKey = "campaign_roi_" . ($entityId ?: 'all') . "_{$from}_{$to}";
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            ct.id as campaign_id,
            ct.campaign_name,
            ct.campaign_type,
            ct.budget,
            COALESCE(SUM(bi.amount), 0) as revenue
        FROM campaign_tracking ct
        LEFT JOIN bookings b ON b.campaign_name = ct.campaign_name
        LEFT JOIN booking_items bi ON bi.booking_id = b.id
        WHERE ct.start_date >= ? AND ct.end_date <= ?
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND ct.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY ct.id, ct.campaign_name, ct.campaign_type, ct.budget";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $campaigns = [];
    foreach ($rows as $row) {
        $rev = floatval($row['revenue']);
        $bud = floatval($row['budget']);
        $roi = $bud > 0 ? (($rev - $bud) / $bud) * 100 : 0;

        $campaigns[] = [
            'campaign_id' => $row['campaign_id'],
            'campaign_name' => $row['campaign_name'],
            'campaign_type' => $row['campaign_type'],
            'budget' => $bud,
            'revenue' => $rev,
            'roi_pct' => $roi
        ];
    }

    setCache($pdo, $cacheKey, $entityId, $campaigns);
    return $campaigns;
}

// 11. Target vs Achievement
function getTargetVsAchievement($pdo, $period, $date, $userId = null, $entityId = null) {
    $cacheKey = "target_ach_" . ($entityId ?: 'all') . "_{$period}_{$date}_" . ($userId ?: 'all');
    $cached = getCache($pdo, $cacheKey, $entityId);
    if ($cached !== null) return $cached;

    $query = "
        SELECT 
            t.id,
            t.user_id,
            COALESCE(u.name, u.username) as user_name,
            t.target_type,
            t.target_value,
            t.target_date
        FROM sales_targets t
        JOIN users u ON t.user_id = u.id
        WHERE t.target_period = ? AND t.target_date = ?
    ";
    $params = [$period, $date];
    if ($userId) {
        $query .= " AND t.user_id = ?";
        $params[] = $userId;
    }
    if ($entityId) {
        $query .= " AND t.entity_id = ?";
        $params[] = $entityId;
    }
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $targets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($targets as &$t) {
        $targetDate = $t['target_date'];
        $start = $targetDate;
        if ($period === 'monthly') {
            $end = date('Y-m-t', strtotime($targetDate));
        } elseif ($period === 'quarterly') {
            $end = date('Y-m-d', strtotime($targetDate . ' +3 months -1 day'));
        } else {
            $end = date('Y-m-d', strtotime($targetDate . ' +1 year -1 day'));
        }

        if ($t['target_type'] === 'revenue') {
            $aQuery = "
                SELECT COALESCE(SUM(bi.amount), 0)
                FROM bookings b
                JOIN booking_items bi ON bi.booking_id = b.id
                WHERE b.created_by = ? AND b.created_at BETWEEN ? AND ?
            ";
            $aStmt = $pdo->prepare($aQuery);
            $aStmt->execute([$t['user_id'], $start . ' 00:00:00', $end . ' 23:59:59']);
            $achieved = floatval($aStmt->fetchColumn() ?: 0);
        } elseif ($t['target_type'] === 'bookings') {
            $aQuery = "
                SELECT COUNT(id)
                FROM bookings
                WHERE created_by = ? AND created_at BETWEEN ? AND ?
            ";
            $aStmt = $pdo->prepare($aQuery);
            $aStmt->execute([$t['user_id'], $start . ' 00:00:00', $end . ' 23:59:59']);
            $achieved = floatval($aStmt->fetchColumn() ?: 0);
        } else {
            $aQuery = "
                SELECT COUNT(DISTINCT client_id)
                FROM bookings
                WHERE created_by = ? AND created_at BETWEEN ? AND ?
            ";
            $aStmt = $pdo->prepare($aQuery);
            $aStmt->execute([$t['user_id'], $start . ' 00:00:00', $end . ' 23:59:59']);
            $achieved = floatval($aStmt->fetchColumn() ?: 0);
        }

        $t['achieved_value'] = $achieved;
        $t['achievement_pct'] = $t['target_value'] > 0 ? round(($achieved / $t['target_value']) * 100, 1) : 0;
        $t['status'] = $t['achievement_pct'] >= 100 ? 'exceeded' : ($t['achievement_pct'] >= 75 ? 'on_track' : 'at_risk');
    }

    setCache($pdo, $cacheKey, $entityId, $targets);
    return $targets;
}

// ---------------------------------------------------------
// PREMIUM REPORTS MODULE FUNCTIONS
// ---------------------------------------------------------

// 12. Campaign Reports
function getCampaignReports($pdo, $status = 'all', $from = null, $to = null, $entityId = null) {
    // Basic stub, assuming campaign_tracking exists as per getCampaignROI
    $query = "
        SELECT 
            id, campaign_name, campaign_type, start_date, end_date, budget, status
        FROM campaign_tracking
        WHERE 1=1
    ";
    $params = [];
    if ($status !== 'all') {
        $query .= " AND status = ?";
        $params[] = $status;
    }
    if ($from && $to) {
        $query .= " AND start_date >= ? AND end_date <= ?";
        $params[] = $from;
        $params[] = $to;
    }
    if ($entityId) {
        $query .= " AND entity_id = ?";
        $params[] = $entityId;
    }
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 13. Client Outstanding & Payment Aging
function getClientOutstanding($pdo, $entityId = null) {
    $query = "
        SELECT 
            p.id as client_id,
            p.name as client_name,
            COUNT(i.id) as unpaid_invoices,
            SUM(i.total_amount) as total_billed,
            SUM(i.total_amount - COALESCE((SELECT SUM(amount) FROM payments pay WHERE pay.invoice_id = i.id), 0)) as total_outstanding,
            SUM(CASE WHEN DATEDIFF(CURDATE(), i.created_at) <= 30 THEN (i.total_amount - COALESCE((SELECT SUM(amount) FROM payments pay WHERE pay.invoice_id = i.id), 0)) ELSE 0 END) as age_0_30,
            SUM(CASE WHEN DATEDIFF(CURDATE(), i.created_at) > 30 AND DATEDIFF(CURDATE(), i.created_at) <= 60 THEN (i.total_amount - COALESCE((SELECT SUM(amount) FROM payments pay WHERE pay.invoice_id = i.id), 0)) ELSE 0 END) as age_31_60,
            SUM(CASE WHEN DATEDIFF(CURDATE(), i.created_at) > 60 AND DATEDIFF(CURDATE(), i.created_at) <= 90 THEN (i.total_amount - COALESCE((SELECT SUM(amount) FROM payments pay WHERE pay.invoice_id = i.id), 0)) ELSE 0 END) as age_61_90,
            SUM(CASE WHEN DATEDIFF(CURDATE(), i.created_at) > 90 THEN (i.total_amount - COALESCE((SELECT SUM(amount) FROM payments pay WHERE pay.invoice_id = i.id), 0)) ELSE 0 END) as age_90_plus
        FROM invoices i
        JOIN bookings b ON i.booking_id = b.id
        JOIN partners p ON b.client_id = p.id
        WHERE i.payment_status != 'paid' AND i.type = 'tax'
    ";
    $params = [];
    if ($entityId) {
        $query .= " AND i.entity_id = ?";
        $params[] = $entityId;
    }
    $query .= " GROUP BY p.id, p.name HAVING total_outstanding > 0 ORDER BY total_outstanding DESC";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 14. Vendor Payments & Purchase Summary
function getVendorPayments($pdo, $from, $to, $entityId = null) {
    // Money paid out in the period: approved vendor payments (payments.type = 'payable') for the active company,
    // plus Flex Mounting payments to labour contractors (not partners, so listed with a "(Flex Mounting)" tag).
    $query = "
        SELECT p.id as vendor_id, p.name as vendor_name, pay.payment_date, pay.amount, pay.payment_mode, pay.transaction_id, pay.notes
        FROM payments pay
        JOIN partners p ON pay.partner_id = p.id
        WHERE pay.type = 'payable'
          AND (pay.approval_status = 'approved' OR pay.approval_status IS NULL OR pay.approval_status = '')
          AND pay.payment_date BETWEEN ? AND ?
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND pay.entity_id = ?";
        $params[] = $entityId;
    }
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    try {
        $mq = "SELECT NULL as vendor_id, CONCAT(mp.contractor_name, ' (Flex Mounting)') as vendor_name, mp.paid_date as payment_date, mp.amount,
                      mp.payment_mode, mp.payment_ref as transaction_id, CONCAT('Against ', t.trip_number, IFNULL(CONCAT(' - ', mp.notes), '')) as notes
               FROM mounting_payments mp JOIN mounting_trips t ON t.id = mp.trip_id
               WHERE mp.kind = 'payment' AND mp.status = 'active' AND mp.paid_date BETWEEN ? AND ?";
        $mp = [$from, $to];
        if ($entityId) { $mq .= " AND (t.entity_id = ? OR t.entity_id IS NULL)"; $mp[] = $entityId; }
        $m = $pdo->prepare($mq);
        $m->execute($mp);
        $rows = array_merge($rows, $m->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        // Flex Mounting tables not migrated on this database
    }

    usort($rows, fn($a, $b) => strcmp($b['payment_date'], $a['payment_date']));
    return $rows;
}

// 15. Inventory: Dead / Available Sites
function getInventoryStatus($pdo, $status = 'available') {
    // status: booked = a rental is running today (sites.status is never set to it), maintenance = marked so on the site, available = the rest
    $query = "
        SELECT x.id, x.site_code, x.name, x.city, x.type, x.card_rate, x.current_client, x.current_campaign, x.current_end_date,
            CASE WHEN x.current_campaign IS NOT NULL THEN 'booked' WHEN x.status = 'maintenance' THEN 'maintenance' ELSE 'available' END as status
        FROM (SELECT s.*, " . siteCurrentRentalSelect() . " FROM sites s) x
        HAVING status = ?
        ORDER BY x.current_end_date, x.site_code
    ";
    $stmt = $pdo->prepare($query);
    $stmt->execute([$status]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 16. Financial: GST Report
function getGSTReport($pdo, $from, $to, $entityId = null) {
    // Outward GST (Sales)
    $query = "
        SELECT 
            i.invoice_number, COALESCE(i.invoice_date, DATE(i.created_at)) as date,
            p.name as client_name, p.gstin,
            i.sub_total as taxable_value,
            i.cgst, i.sgst, i.igst,
            i.total_amount
        FROM invoices i
        JOIN bookings b ON i.booking_id = b.id
        JOIN partners p ON b.client_id = p.id
        WHERE i.type = 'tax' AND i.approval_status = 'approved'
          AND COALESCE(i.invoice_date, DATE(i.created_at)) BETWEEN ? AND ?
    ";
    // GST month = invoice date (what is filed), not the day the record was created; rejected/pending invoices excluded
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND i.entity_id = ?";
        $params[] = $entityId;
    }
    // Non-GST quotation bills are not filed
    if ($pdo->query("SHOW COLUMNS FROM invoices LIKE 'is_quotation'")->fetch()) {
        $query .= " AND i.is_quotation = 0";
    }
    $query .= " ORDER BY date, i.invoice_number";
    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// 17. Financial: P&L (Derived)
function getPnLReport($pdo, $from, $to, $entityId = null) {
    // Accrual P&L for the period, amounts before GST (GST is neither income nor expense).
    //   Revenue      = approved tax invoices (taxable value, by invoice date)
    //                + approved final client printing / mounting invoices (by invoice date)
    //   Direct costs = cost of the bookings invoiced in the period, taken from the booking lines:
    //                    purchase cost of traded (TA) sites, printing cost and mounting-vendor cost of all sites.
    //                  Own (HA) sites carry no purchase cost here; their landlord rent is the operating expense below.
    //                  A booking billed in several invoices is costed in proportion to each invoice's taxable value,
    //                  so its cost is never counted twice.
    //                + approved Flex Mounting entries (by entry date)
    //   Operating    = landlord rent of self (HA) sites, spread over each rent period.
    $ent = $entityId ? intval($entityId) : null;
    $one = function ($sql, $params) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return round(floatval($st->fetchColumn() ?: 0), 2);
    };
    $invDate = "COALESCE(i.invoice_date, DATE(i.created_at))";
    $entInv = $ent ? " AND i.entity_id = $ent" : "";

    $rental = $one("SELECT SUM(i.sub_total) FROM invoices i
                    WHERE i.type = 'tax' AND i.approval_status = 'approved' AND $invDate BETWEEN ? AND ? $entInv", [$from, $to]);
    $clientPrint = $one("SELECT SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) FROM client_printing_rates r LEFT JOIN sites s ON s.id = r.site_id
                         WHERE r.is_final_invoice = 1 AND r.approval_status = 'approved'
                           AND COALESCE(r.custom_invoice_date, DATE(r.created_at)) BETWEEN ? AND ?", [$from, $to]);
    $clientMount = $one("SELECT SUM(r.rate_per_sqft * COALESCE(s.width, 0) * COALESCE(s.height, 0)) FROM client_mounting_rates r LEFT JOIN sites s ON s.id = r.site_id
                         WHERE r.is_final_invoice = 1 AND r.approval_status = 'approved'
                           AND COALESCE(r.custom_invoice_date, DATE(r.created_at)) BETWEEN ? AND ?", [$from, $to]);

    // Booking costs, apportioned by the share of each booking's taxable value invoiced in the period
    $st = $pdo->prepare("
        SELECT COALESCE(SUM(bc.purchase * inv.share), 0) AS purchase,
               COALESCE(SUM(bc.printing * inv.share), 0) AS printing,
               COALESCE(SUM(bc.mounting * inv.share), 0) AS mounting
        FROM (
            SELECT i.booking_id,
                   SUM(CASE WHEN $invDate BETWEEN ? AND ? THEN i.sub_total ELSE 0 END) / NULLIF(SUM(i.sub_total), 0) AS share
            FROM invoices i
            WHERE i.type = 'tax' AND i.approval_status = 'approved' $entInv
            GROUP BY i.booking_id
            HAVING SUM(CASE WHEN $invDate BETWEEN ? AND ? THEN 1 ELSE 0 END) > 0
        ) inv
        JOIN (
            SELECT bi.booking_id,
                   SUM(CASE WHEN COALESCE(s.owner_type, 'TA') = 'TA' THEN COALESCE(bi.purchase_amount, 0) ELSE 0 END) AS purchase,
                   SUM(CASE WHEN bi.printing_amount REGEXP '^-?[0-9]+(\\.[0-9]+)?$' THEN CAST(bi.printing_amount AS DECIMAL(15,2)) ELSE 0 END) AS printing,
                   SUM(COALESCE(bi.mounting_amount, 0)) AS mounting
            FROM booking_items bi LEFT JOIN sites s ON s.id = bi.site_id
            GROUP BY bi.booking_id
        ) bc ON bc.booking_id = inv.booking_id");
    $st->execute([$from, $to, $from, $to]);
    $bc = $st->fetch(PDO::FETCH_ASSOC);
    $sitePurchase = round(floatval($bc['purchase']), 2);
    $printing = round(floatval($bc['printing']), 2);
    $bookingMounting = round(floatval($bc['mounting']), 2);

    $flexMounting = 0.0;
    try {
        $flexMounting = $one("SELECT SUM(t.total_amount) FROM mounting_trips t WHERE t.approval_status = 'approved' AND t.trip_date BETWEEN ? AND ?"
                             . ($ent ? " AND (t.entity_id = $ent OR t.entity_id IS NULL)" : ""), [$from, $to]);
    } catch (PDOException $e) {
        $flexMounting = 0.0; // Flex Mounting tables not migrated on this database
    }

    include_once __DIR__ . '/landlord_functions.php';
    $landlordRent = round(landlordRentForPeriod($pdo, $from, $to, null, $entityId)['total'], 2);

    $revenue = round($rental + $clientPrint + $clientMount, 2);
    $direct = round($sitePurchase + $printing + $bookingMounting + $flexMounting, 2);
    $gross = round($revenue - $direct, 2);
    return [
        'sales_revenue' => $revenue,
        'rental_revenue' => $rental,
        'printing_revenue' => $clientPrint,
        'mounting_revenue' => $clientMount,
        'direct_costs' => $direct,
        'site_purchase_costs' => $sitePurchase,
        'printing_costs' => $printing,
        'mounting_costs' => round($bookingMounting + $flexMounting, 2),
        'flex_mounting_costs' => $flexMounting,
        'gross_profit' => $gross,
        'landlord_rent' => $landlordRent,
        'operating_expenses' => $landlordRent,
        'net_profit' => round($gross - $landlordRent, 2),
    ];
}

// 18. Financial: Cash Flow (Derived from payments)
function getCashFlowReport($pdo, $from, $to, $entityId = null) {
    // Cash in = approved client receipts (type 'receivable'), cash out = approved vendor payments (type 'payable'),
    // by payment date, for the active company. Pending/rejected entries are not money moved.
    $query = "
        SELECT type, SUM(amount) as total
        FROM payments
        WHERE payment_date BETWEEN ? AND ?
          AND (approval_status = 'approved' OR approval_status IS NULL OR approval_status = '')
    ";
    $params = [$from, $to];
    if ($entityId) {
        $query .= " AND entity_id = ?";
        $params[] = $entityId;
    }
    $stmt = $pdo->prepare($query . " GROUP BY type");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $cashIn = 0; $cashOut = 0;
    foreach ($rows as $r) {
        if ($r['type'] === 'receivable') $cashIn = floatval($r['total']);
        if ($r['type'] === 'payable') $cashOut = floatval($r['total']);
    }
    return [
        'cash_in' => $cashIn,
        'cash_out' => $cashOut,
        'net_cash_flow' => $cashIn - $cashOut
    ];
}

// 19. Financial: Party Ledger
function getPartyLedger($pdo, $partnerId, $from, $to) {
    // Fetch opening balance (all transactions before $from)
    // For a client (receivable): invoices add to balance, payments reduce balance
    // For a vendor (payable): bills add to balance, payments reduce balance
    // Since our schema uses 'invoices' for sales, and proposals for vendor POs (we only have payments for vendors right now),
    // let's create a combined statement.
    
    // Invoices (Sales to client)
    $qInv = "
        SELECT i.created_at as date, i.invoice_number as ref, 'Invoice' as type, i.total_amount as debit, 0 as credit
        FROM invoices i
        JOIN bookings b ON i.booking_id = b.id
        WHERE b.client_id = ? AND DATE(i.created_at) BETWEEN ? AND ?
    ";
    
    // Payments received/sent
    $qPay = "
        SELECT p.payment_date as date, p.transaction_id as ref, CONCAT('Payment (', p.payment_mode, ')') as type, 
               CASE WHEN p.type = 'debit' THEN p.amount ELSE 0 END as debit,
               CASE WHEN p.type = 'credit' THEN p.amount ELSE 0 END as credit
        FROM payments p
        WHERE p.partner_id = ? AND p.payment_date BETWEEN ? AND ?
    ";
    
    $stmt1 = $pdo->prepare($qInv);
    $stmt1->execute([$partnerId, $from, $to]);
    $invoices = $stmt1->fetchAll(PDO::FETCH_ASSOC);
    
    $stmt2 = $pdo->prepare($qPay);
    $stmt2->execute([$partnerId, $from, $to]);
    $payments = $stmt2->fetchAll(PDO::FETCH_ASSOC);
    
    $ledger = array_merge($invoices, $payments);
    
    // Sort by date
    usort($ledger, function($a, $b) {
        return strtotime($a['date']) - strtotime($b['date']);
    });
    
    return $ledger;
}

