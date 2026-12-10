<?php
/**
 * Godown flex stock: every flex that goes into the godown (stock in) and every flex taken out (stock out).
 * One row per entry in flex_stock_entries. A stock-out always points at the stock-in lot it came from
 * (source_entry_id), so the remaining pieces, campaign and display of every lot stay exact.
 * Sizes are in feet (decimals allowed); sq.ft = length x width x pieces.
 * UI contract: docs/GODOWN_FLEX_ANTIGRAVITY_PROMPT.md. API: ajax/flex_stock.php.
 */
require_once __DIR__ . '/trash_helper.php';

const FLEX_MODULE = 'godown_flex';
const FLEX_OUT_REASONS = [
    'site_mounting'   => 'Mounting at site',
    'client_delivery' => 'Given to client',
    'reuse'           => 'Reused for another campaign',
    'damaged'         => 'Damaged / scrapped',
    'vendor_return'   => 'Returned to vendor',
    'other'           => 'Other',
];

class FlexError extends Exception {}

function flexEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS flex_stock_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        entry_type ENUM('in','out') NOT NULL,
        entry_date DATE NOT NULL,
        source_entry_id INT NULL COMMENT 'stock-out: the stock-in lot it came from',
        length_ft DECIMAL(8,2) NOT NULL,
        width_ft DECIMAL(8,2) NOT NULL,
        pieces INT NOT NULL DEFAULT 1,
        sqft_each DECIMAL(12,2) NOT NULL,
        total_sqft DECIMAL(12,2) NOT NULL,
        campaign VARCHAR(200) NULL,
        display_name VARCHAR(200) NULL COMMENT 'which display / creative',
        booking_id INT NULL,
        client_id INT NULL,
        reason VARCHAR(30) NULL COMMENT 'stock-out reason key',
        site_name VARCHAR(200) NULL COMMENT 'stock-out: where it went',
        remarks TEXT NULL,
        handled_by INT NOT NULL COMMENT 'registered user who brought it in / took it out',
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_type_date (entry_type, entry_date),
        KEY idx_source (source_entry_id),
        KEY idx_handled (handled_by),
        KEY idx_booking (booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // First run only: default rights for non-admin roles (view + add, no delete). Admin changes them in Users > Permissions.
    if (!$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE module_key = '" . FLEX_MODULE . "'")->fetchColumn()) {
        $ins = $pdo->prepare("INSERT INTO role_permissions (role, module_key, can_view, can_add, can_edit, can_delete) VALUES (?, ?, 1, 1, 0, 0)");
        foreach (['manager', 'sales', 'staff'] as $role) $ins->execute([$role, FLEX_MODULE]);
    }
    $done = true;
}

function flexUserId(): int { return (int)($_SESSION['user_id'] ?? 0); }
function flexIsAdmin(): bool { return ($_SESSION['user_role'] ?? '') === 'admin'; }
function flexCan(string $what): bool {
    if (flexIsAdmin()) return true;
    switch ($what) {
        case 'view':   return canView(FLEX_MODULE);
        case 'add':    return canAdd(FLEX_MODULE);
        case 'delete': return canDelete(FLEX_MODULE);
    }
    return false;
}

function flexNum($v): float { return round((float)str_replace(',', '', (string)$v), 2); }

function flexCleanDate(?string $d, string $field = 'Date'): string {
    $d = trim((string)$d);
    if ($d === '') return date('Y-m-d');
    $dt = DateTime::createFromFormat('Y-m-d', $d);
    if (!$dt || $dt->format('Y-m-d') !== $d) throw new FlexError("$field is not valid.");
    if ($d > date('Y-m-d')) throw new FlexError("$field cannot be in the future.");
    return $d;
}

/** The user who physically brought in / took out the flex: must be an active registered user (default: me). */
function flexHandledBy(PDO $pdo, $id): int {
    $id = (int)$id ?: flexUserId();
    $st = $pdo->prepare("SELECT id FROM users WHERE id = ? AND status = 'active'");
    $st->execute([$id]);
    if (!$st->fetchColumn()) throw new FlexError('Choose a registered user for "Handled by".');
    return $id;
}

/** Remaining pieces of a stock-in lot (pieces in minus all stock-outs from it). */
function flexRemaining(PDO $pdo, int $inId): int {
    $st = $pdo->prepare("SELECT e.pieces - COALESCE((SELECT SUM(o.pieces) FROM flex_stock_entries o WHERE o.source_entry_id = e.id AND o.entry_type = 'out'), 0)
                         FROM flex_stock_entries e WHERE e.id = ? AND e.entry_type = 'in'");
    $st->execute([$inId]);
    $v = $st->fetchColumn();
    return $v === false ? -1 : (int)$v;
}

/**
 * Stock in. $in: entry_date, length_ft, width_ft, pieces, campaign, display_name, booking_id, handled_by, remarks.
 * Campaign is required unless a booking is chosen (then the booking's campaign is used when empty).
 */
function flexStockIn(PDO $pdo, array $in): array {
    if (!flexCan('add')) throw new FlexError('You do not have permission to add flex stock.');
    $date = flexCleanDate($in['entry_date'] ?? null);
    $len = flexNum($in['length_ft'] ?? 0);
    $wid = flexNum($in['width_ft'] ?? 0);
    $pcs = (int)($in['pieces'] ?? 1);
    if ($len <= 0 || $wid <= 0) throw new FlexError('Enter the length and width in feet.');
    if ($len > 1000 || $wid > 1000) throw new FlexError('Size looks wrong: length and width are in feet.');
    if ($pcs < 1 || $pcs > 10000) throw new FlexError('Number of flex must be at least 1.');

    $bookingId = (int)($in['booking_id'] ?? 0) ?: null;
    $clientId = null;
    $campaign = trim((string)($in['campaign'] ?? ''));
    if ($bookingId) {
        $st = $pdo->prepare("SELECT id, client_id, campaign_name FROM bookings WHERE id = ?");
        $st->execute([$bookingId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) throw new FlexError('Booking not found.');
        $clientId = $b['client_id'] ? (int)$b['client_id'] : null;
        if ($campaign === '') $campaign = (string)$b['campaign_name'];
    }
    if ($campaign === '') throw new FlexError('Enter the campaign (or choose a booking).');
    $display = trim((string)($in['display_name'] ?? ''));
    $each = round($len * $wid, 2);

    $pdo->prepare("INSERT INTO flex_stock_entries (entry_type, entry_date, length_ft, width_ft, pieces, sqft_each, total_sqft, campaign, display_name,
                   booking_id, client_id, remarks, handled_by, created_by) VALUES ('in', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$date, $len, $wid, $pcs, $each, round($each * $pcs, 2), mb_substr($campaign, 0, 200), $display !== '' ? mb_substr($display, 0, 200) : null,
                   $bookingId, $clientId, trim((string)($in['remarks'] ?? '')) ?: null, flexHandledBy($pdo, $in['handled_by'] ?? 0), flexUserId() ?: null]);
    $id = (int)$pdo->lastInsertId();
    if (function_exists('logActivity')) logActivity('flex_stock_in', 'flex_stock_entries', $id, "Flex in: $pcs x {$len}x{$wid} ft, $campaign");
    return ['id' => $id, 'total_sqft' => round($each * $pcs, 2)];
}

/**
 * Stock out from one stock-in lot. $in: source_entry_id, pieces, entry_date, reason (FLEX_OUT_REASONS key),
 * site_name, handled_by, remarks (required when reason = other). Size, campaign and display come from the lot.
 */
function flexStockOut(PDO $pdo, array $in): array {
    if (!flexCan('add')) throw new FlexError('You do not have permission to take out flex stock.');
    $srcId = (int)($in['source_entry_id'] ?? 0);
    $pcs = (int)($in['pieces'] ?? 1);
    $reason = (string)($in['reason'] ?? '');
    $remarks = trim((string)($in['remarks'] ?? ''));
    if (!isset(FLEX_OUT_REASONS[$reason])) throw new FlexError('Choose why the flex is taken out.');
    if ($reason === 'other' && $remarks === '') throw new FlexError('Write the reason in remarks.');
    if ($pcs < 1) throw new FlexError('Number of flex must be at least 1.');
    $date = flexCleanDate($in['entry_date'] ?? null);
    $handled = flexHandledBy($pdo, $in['handled_by'] ?? 0);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM flex_stock_entries WHERE id = ? AND entry_type = 'in' FOR UPDATE");
        $st->execute([$srcId]);
        $lot = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lot) throw new FlexError('Choose the stock to take out.');
        if ($date < $lot['entry_date']) throw new FlexError('Out date cannot be before the date it came in (' . date('d-m-Y', strtotime($lot['entry_date'])) . ').');
        $left = flexRemaining($pdo, $srcId);
        if ($pcs > $left) throw new FlexError("Only $left flex of this size are left in this stock.");
        $each = (float)$lot['sqft_each'];
        $pdo->prepare("INSERT INTO flex_stock_entries (entry_type, entry_date, source_entry_id, length_ft, width_ft, pieces, sqft_each, total_sqft, campaign, display_name,
                       booking_id, client_id, reason, site_name, remarks, handled_by, created_by) VALUES ('out', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$date, $srcId, $lot['length_ft'], $lot['width_ft'], $pcs, $each, round($each * $pcs, 2), $lot['campaign'], $lot['display_name'],
                       $lot['booking_id'], $lot['client_id'], $reason, trim((string)($in['site_name'] ?? '')) ?: null, $remarks ?: null, $handled, flexUserId() ?: null]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if (function_exists('logActivity')) logActivity('flex_stock_out', 'flex_stock_entries', $id, "Flex out: $pcs x {$lot['length_ft']}x{$lot['width_ft']} ft, " . FLEX_OUT_REASONS[$reason]);
    return ['id' => $id, 'total_sqft' => round($each * $pcs, 2), 'left_in_lot' => $left - $pcs];
}

/** Delete an entry (moved to trash). A stock-in that already has stock-outs cannot be deleted; delete those first. */
function flexDelete(PDO $pdo, int $id): void {
    if (!flexCan('delete')) throw new FlexError('You do not have permission to delete flex entries.');
    $st = $pdo->prepare("SELECT id, entry_type FROM flex_stock_entries WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new FlexError('Entry not found.');
    if ($row['entry_type'] === 'in') {
        $st = $pdo->prepare("SELECT COUNT(*) FROM flex_stock_entries WHERE source_entry_id = ? AND entry_type = 'out'");
        $st->execute([$id]);
        if ($st->fetchColumn() > 0) throw new FlexError('Flex has already been taken out of this stock. Delete those stock-out entries first.');
    }
    move_row_to_trash($pdo, 'flex_stock_entries', 'id', $id, flexUserId() ?: null, 'Deleted from Godown Flex Stock');
    if (function_exists('logActivity')) logActivity('flex_stock_delete', 'flex_stock_entries', $id, 'Flex ' . $row['entry_type'] . ' entry deleted');
}

/** Shared WHERE for list/report filters: from, to, type, handled_by, campaign, size (e.g. "40x20"), reason, booking_id, q. */
function flexWhere(array $f, array &$p, string $a = 'e'): string {
    $w = ['1=1'];
    if (!empty($f['from'])) { $w[] = "$a.entry_date >= ?"; $p[] = flexCleanDate($f['from'], 'From date'); }
    if (!empty($f['to']))   { $w[] = "$a.entry_date <= ?"; $p[] = substr((string)$f['to'], 0, 10); }
    if (in_array($f['type'] ?? '', ['in', 'out'], true)) { $w[] = "$a.entry_type = ?"; $p[] = $f['type']; }
    if (!empty($f['handled_by'])) { $w[] = "$a.handled_by = ?"; $p[] = (int)$f['handled_by']; }
    if (!empty($f['booking_id'])) { $w[] = "$a.booking_id = ?"; $p[] = (int)$f['booking_id']; }
    if (!empty($f['reason']) && isset(FLEX_OUT_REASONS[$f['reason']])) { $w[] = "$a.reason = ?"; $p[] = $f['reason']; }
    if (($c = trim((string)($f['campaign'] ?? ''))) !== '') { $w[] = "$a.campaign = ?"; $p[] = $c; }
    if (preg_match('/^\s*([\d.]+)\s*[x×*]\s*([\d.]+)\s*$/iu', (string)($f['size'] ?? ''), $m)) {
        $w[] = "$a.length_ft = ? AND $a.width_ft = ?"; $p[] = (float)$m[1]; $p[] = (float)$m[2];
    }
    if (($q = trim((string)($f['q'] ?? ''))) !== '') {
        $w[] = "($a.campaign LIKE ? OR $a.display_name LIKE ? OR $a.site_name LIKE ? OR $a.remarks LIKE ?)";
        array_push($p, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    return implode(' AND ', $w);
}

function flexDecorate(array $r): array {
    $fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    return [
        'id' => (int)$r['id'], 'entry_type' => $r['entry_type'], 'entry_date' => $r['entry_date'],
        'source_entry_id' => $r['source_entry_id'] ? (int)$r['source_entry_id'] : null,
        'length_ft' => (float)$r['length_ft'], 'width_ft' => (float)$r['width_ft'], 'size_label' => $fmt($r['length_ft']) . ' x ' . $fmt($r['width_ft']) . ' ft',
        'pieces' => (int)$r['pieces'], 'sqft_each' => (float)$r['sqft_each'], 'total_sqft' => (float)$r['total_sqft'],
        'campaign' => $r['campaign'], 'display_name' => $r['display_name'],
        'booking_id' => $r['booking_id'] ? (int)$r['booking_id'] : null, 'booking_number' => $r['booking_number'] ?? null,
        'client_id' => $r['client_id'] ? (int)$r['client_id'] : null, 'client_name' => $r['client_name'] ?? null,
        'reason' => $r['reason'], 'reason_label' => $r['reason'] ? (FLEX_OUT_REASONS[$r['reason']] ?? $r['reason']) : null,
        'site_name' => $r['site_name'], 'remarks' => $r['remarks'],
        'handled_by' => (int)$r['handled_by'], 'handled_by_name' => $r['handled_by_name'] ?? null,
        'created_by_name' => $r['created_by_name'] ?? null, 'created_at' => $r['created_at'],
    ];
}

const FLEX_SELECT = "SELECT e.*, b.booking_number, p.name AS client_name, hu.name AS handled_by_name, cu.name AS created_by_name
    FROM flex_stock_entries e
    LEFT JOIN bookings b ON b.id = e.booking_id
    LEFT JOIN partners p ON p.id = e.client_id
    LEFT JOIN users hu ON hu.id = e.handled_by
    LEFT JOIN users cu ON cu.id = e.created_by";

/** Register of all entries (in and out), newest first, with totals for the filter. */
function flexList(PDO $pdo, array $f): array {
    $p = [];
    $where = flexWhere($f, $p);
    $perPage = max(1, min(500, (int)($f['per_page'] ?? 50)));
    $page = max(1, (int)($f['page'] ?? 1));
    $st = $pdo->prepare("SELECT COUNT(*) AS n,
            COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.pieces END),0) AS in_pieces, COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.total_sqft END),0) AS in_sqft,
            COALESCE(SUM(CASE WHEN e.entry_type='out' THEN e.pieces END),0) AS out_pieces, COALESCE(SUM(CASE WHEN e.entry_type='out' THEN e.total_sqft END),0) AS out_sqft
            FROM flex_stock_entries e WHERE $where");
    $st->execute($p);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    $st = $pdo->prepare(FLEX_SELECT . " WHERE $where ORDER BY e.entry_date DESC, e.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
    $st->execute($p);
    return [
        'rows' => array_map('flexDecorate', $st->fetchAll(PDO::FETCH_ASSOC)),
        'total' => (int)$t['n'], 'page' => $page, 'per_page' => $perPage,
        'totals' => ['in_pieces' => (int)$t['in_pieces'], 'in_sqft' => (float)$t['in_sqft'], 'out_pieces' => (int)$t['out_pieces'], 'out_sqft' => (float)$t['out_sqft']],
    ];
}

/**
 * Stock in the godown as on a date (default today): every stock-in lot with pieces left, plus a summary by size.
 * Filters: as_on, campaign, size, booking_id, q. include_empty=1 also lists lots that are fully taken out.
 */
function flexStock(PDO $pdo, array $f): array {
    $asOn = !empty($f['as_on']) ? flexCleanDate($f['as_on'], 'As-on date') : date('Y-m-d');
    $p = [$asOn];
    $where = flexWhere(array_intersect_key($f, array_flip(['campaign', 'size', 'booking_id', 'q'])), $p);
    // Pieces taken out up to the as-on date, added as a column to the shared SELECT
    $sql = str_replace("SELECT e.*,", "SELECT e.*, (SELECT COALESCE(SUM(o.pieces),0) FROM flex_stock_entries o WHERE o.source_entry_id = e.id AND o.entry_type = 'out' AND o.entry_date <= ?) AS out_pieces,", FLEX_SELECT)
         . " WHERE e.entry_type = 'in' AND e.entry_date <= ? AND $where ORDER BY e.entry_date DESC, e.id DESC";
    $st = $pdo->prepare($sql);
    $st->execute(array_merge([$asOn], $p));
    $lots = []; $bySize = []; $tot = ['lots' => 0, 'pieces' => 0, 'sqft' => 0.0];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $left = (int)$r['pieces'] - (int)$r['out_pieces'];
        if ($left <= 0 && empty($f['include_empty'])) continue;
        $d = flexDecorate($r);
        $d['pieces_out'] = (int)$r['out_pieces'];
        $d['pieces_left'] = $left;
        $d['sqft_left'] = round($left * (float)$r['sqft_each'], 2);
        $d['days_in_godown'] = (int)floor((strtotime($asOn) - strtotime($r['entry_date'])) / 86400);
        $lots[] = $d;
        if ($left > 0) {
            $k = $d['size_label'];
            $bySize[$k] = $bySize[$k] ?? ['size_label' => $k, 'length_ft' => $d['length_ft'], 'width_ft' => $d['width_ft'], 'pieces' => 0, 'sqft' => 0.0, 'lots' => 0];
            $bySize[$k]['pieces'] += $left; $bySize[$k]['sqft'] = round($bySize[$k]['sqft'] + $d['sqft_left'], 2); $bySize[$k]['lots']++;
            $tot['lots']++; $tot['pieces'] += $left; $tot['sqft'] = round($tot['sqft'] + $d['sqft_left'], 2);
        }
    }
    usort($bySize, fn($a, $b) => $b['sqft'] <=> $a['sqft']);
    return ['as_on' => $asOn, 'lots' => $lots, 'by_size' => array_values($bySize), 'totals' => $tot];
}

/**
 * Reports for a date range (default: this month): totals, opening/closing stock, and in/out grouped by user, campaign,
 * size and out-reason. Filters as flexWhere (type is ignored; both directions are reported).
 */
function flexReport(PDO $pdo, array $f): array {
    $from = !empty($f['from']) ? flexCleanDate($f['from'], 'From date') : date('Y-m-01');
    $to = !empty($f['to']) ? substr((string)$f['to'], 0, 10) : date('Y-m-d');
    if ($to < $from) throw new FlexError('"To" date is before "From" date.');
    $f['from'] = $from; $f['to'] = $to; unset($f['type']);
    $p = [];
    $where = flexWhere($f, $p);
    $sum = "COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.pieces END),0) AS in_pieces, COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.total_sqft END),0) AS in_sqft,
            COALESCE(SUM(CASE WHEN e.entry_type='out' THEN e.pieces END),0) AS out_pieces, COALESCE(SUM(CASE WHEN e.entry_type='out' THEN e.total_sqft END),0) AS out_sqft,
            SUM(e.entry_type='in') AS in_entries, SUM(e.entry_type='out') AS out_entries";
    $num = function (array $r) {
        foreach (['in_pieces', 'out_pieces', 'in_entries', 'out_entries'] as $k) $r[$k] = (int)($r[$k] ?? 0);
        foreach (['in_sqft', 'out_sqft'] as $k) $r[$k] = round((float)($r[$k] ?? 0), 2);
        return $r;
    };
    $group = function (string $select, string $groupBy, string $order) use ($pdo, $where, $p, $sum, $num) {
        $st = $pdo->prepare("SELECT $select, $sum FROM flex_stock_entries e LEFT JOIN users hu ON hu.id = e.handled_by WHERE $where GROUP BY $groupBy ORDER BY $order");
        $st->execute($p);
        return array_map($num, $st->fetchAll(PDO::FETCH_ASSOC));
    };
    $st = $pdo->prepare("SELECT $sum FROM flex_stock_entries e WHERE $where");
    $st->execute($p);
    $totals = $num($st->fetch(PDO::FETCH_ASSOC));

    // Stock in the godown before the range and at its end (whole godown; campaign/size filters applied)
    $stockAt = function (string $date) use ($pdo, $f) {
        $q = []; $w = flexWhere(array_intersect_key($f, array_flip(['campaign', 'size', 'booking_id'])), $q);
        $st = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.pieces ELSE -e.pieces END),0) AS pieces,
                                    COALESCE(SUM(CASE WHEN e.entry_type='in' THEN e.total_sqft ELSE -e.total_sqft END),0) AS sqft
                             FROM flex_stock_entries e WHERE e.entry_date <= ? AND $w");
        $st->execute(array_merge([$date], $q));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return ['pieces' => (int)$r['pieces'], 'sqft' => round((float)$r['sqft'], 2)];
    };

    $byReason = [];
    foreach ($group("e.reason", "e.reason", "out_sqft DESC") as $r) {
        if ($r['reason'] === null) continue;
        $byReason[] = ['reason' => $r['reason'], 'reason_label' => FLEX_OUT_REASONS[$r['reason']] ?? $r['reason'], 'out_pieces' => $r['out_pieces'], 'out_sqft' => $r['out_sqft'], 'out_entries' => $r['out_entries']];
    }
    $bySize = array_map(function ($r) {
        $fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
        $r['size_label'] = $fmt($r['length_ft']) . ' x ' . $fmt($r['width_ft']) . ' ft';
        $r['length_ft'] = (float)$r['length_ft']; $r['width_ft'] = (float)$r['width_ft'];
        return $r;
    }, $group("e.length_ft, e.width_ft", "e.length_ft, e.width_ft", "SUM(e.total_sqft) DESC"));

    return [
        'from' => $from, 'to' => $to, 'totals' => $totals,
        'opening_stock' => $stockAt(date('Y-m-d', strtotime($from . ' -1 day'))), 'closing_stock' => $stockAt($to),
        'by_user' => array_map(function ($r) { $r['handled_by'] = (int)$r['handled_by']; return $r; },
                               $group("e.handled_by, hu.name AS user_name", "e.handled_by, hu.name", "hu.name")),
        'by_campaign' => $group("e.campaign", "e.campaign", "SUM(e.total_sqft) DESC"),
        'by_size' => $bySize,
        'by_reason' => $byReason,
    ];
}

/** Dropdown data for the page. */
function flexMeta(PDO $pdo): array {
    $kv = fn($arr) => array_map(fn($k, $v) => ['key' => $k, 'label' => $v], array_keys($arr), $arr);
    return [
        'users' => $pdo->query("SELECT id, name, role FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),
        'reasons' => $kv(FLEX_OUT_REASONS),
        'campaigns' => $pdo->query("SELECT DISTINCT campaign FROM flex_stock_entries WHERE campaign IS NOT NULL AND campaign <> '' ORDER BY campaign")->fetchAll(PDO::FETCH_COLUMN),
        'sizes' => array_map(function ($r) {
            $fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
            return $fmt($r['length_ft']) . 'x' . $fmt($r['width_ft']);
        }, $pdo->query("SELECT DISTINCT length_ft, width_ft FROM flex_stock_entries ORDER BY length_ft DESC, width_ft DESC")->fetchAll(PDO::FETCH_ASSOC)),
        'me' => flexUserId(), 'today' => date('Y-m-d'),
        'can' => ['add' => flexCan('add'), 'delete' => flexCan('delete')],
    ];
}

/** Booking search for the stock-in form (optional link to a booking). */
function flexBookingSearch(PDO $pdo, string $q): array {
    if (mb_strlen($q) < 2) return [];
    $st = $pdo->prepare("SELECT b.id, b.booking_number, b.campaign_name, p.name AS client_name FROM bookings b LEFT JOIN partners p ON p.id = b.client_id
                         WHERE b.booking_number LIKE ? OR b.campaign_name LIKE ? OR p.name LIKE ? ORDER BY b.id DESC LIMIT 15");
    $st->execute(["%$q%", "%$q%", "%$q%"]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
