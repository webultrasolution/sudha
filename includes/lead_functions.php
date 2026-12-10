<?php
/**
 * Lead management: schema, rules and queries (Phase 1).
 * Used by ajax/leads.php. UI pages must go through that endpoint, not these functions directly.
 *
 * Tables (all additive; contact_leads is never changed):
 *   leads, lead_activities, lead_followups
 */

const LEAD_STAGES = [
    'new'           => ['label' => 'New',           'color' => '#3b82f6'],
    'contacted'     => ['label' => 'Contacted',     'color' => '#8b5cf6'],
    'interested'    => ['label' => 'Interested',    'color' => '#f59e0b'],
    'proposal_sent' => ['label' => 'Proposal Sent', 'color' => '#06b6d4'],
    'negotiation'   => ['label' => 'Negotiation',   'color' => '#ec4899'],
    'won'           => ['label' => 'Won',           'color' => '#10b981'],
    'lost'          => ['label' => 'Lost',          'color' => '#ef4444'],
];

const LEAD_SOURCES = [
    'website' => 'Website', 'phone_call' => 'Phone Call', 'walk_in' => 'Walk-in', 'referral' => 'Referral',
    'whatsapp' => 'WhatsApp', 'meta_ads' => 'Meta Ads (FB/Insta)', 'google' => 'Google',
    'existing_client' => 'Existing Client', 'other' => 'Other',
];

const LEAD_TEMPERATURES = ['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold'];

// Call outcomes and what they do. after_minutes: default next follow-up; ask_time: UI should ask for a time.
const LEAD_CALL_OUTCOMES = [
    'not_picked'      => ['label' => 'Not Picked',      'after_minutes' => 120,  'temperature' => null,   'stage' => null,         'ask_time' => false],
    'busy'            => ['label' => 'Busy',            'after_minutes' => 60,   'temperature' => null,   'stage' => null,         'ask_time' => false],
    'switched_off'    => ['label' => 'Switched Off',    'after_minutes' => 240,  'temperature' => null,   'stage' => null,         'ask_time' => false],
    'connected'       => ['label' => 'Connected',       'after_minutes' => 1440, 'temperature' => null,   'stage' => 'contacted',  'ask_time' => false],
    'interested'      => ['label' => 'Interested',      'after_minutes' => 1440, 'temperature' => 'hot',  'stage' => 'interested', 'ask_time' => false],
    'call_back_later' => ['label' => 'Call Back Later', 'after_minutes' => null, 'temperature' => null,   'stage' => 'contacted',  'ask_time' => true],
    'not_interested'  => ['label' => 'Not Interested',  'after_minutes' => null, 'temperature' => 'cold', 'stage' => null,         'ask_time' => false],
    'wrong_number'    => ['label' => 'Wrong Number',    'after_minutes' => null, 'temperature' => 'cold', 'stage' => null,         'ask_time' => false],
];
// Outcomes that mean we actually spoke to the person
const LEAD_REACHED_OUTCOMES = ['connected', 'interested', 'call_back_later', 'not_interested'];

const LEAD_FOLLOWUP_TYPES = ['call' => 'Call', 'meeting' => 'Meeting', 'site_visit' => 'Site Visit', 'whatsapp' => 'WhatsApp', 'email' => 'Email'];
const LEAD_PRIORITIES     = ['normal' => 'Normal', 'high' => 'High'];
const LEAD_LOST_REASONS   = ['Budget too low', 'Chose competitor', 'Location not available', 'No response', 'Not interested', 'Plan postponed', 'Duplicate / spam', 'Other'];
const LEAD_STAGE_ORDER    = ['new' => 0, 'contacted' => 1, 'interested' => 2, 'proposal_sent' => 3, 'negotiation' => 4, 'won' => 5, 'lost' => 5];

class LeadError extends Exception {}

function leadEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS leads (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_code VARCHAR(20) NULL,
        name VARCHAR(150) NOT NULL,
        company VARCHAR(200) NULL,
        phone VARCHAR(30) NULL,
        alt_phone VARCHAR(30) NULL,
        email VARCHAR(150) NULL,
        city VARCHAR(100) NULL,
        district VARCHAR(100) NULL,
        state VARCHAR(100) NULL,
        source VARCHAR(30) NOT NULL DEFAULT 'other',
        source_detail VARCHAR(255) NULL,
        source_ref VARCHAR(50) NULL,
        media_type VARCHAR(100) NULL,
        locations TEXT NULL,
        budget DECIMAL(14,2) NULL,
        start_date DATE NULL,
        duration_days INT NULL,
        requirement TEXT NULL,
        stage VARCHAR(20) NOT NULL DEFAULT 'new',
        temperature VARCHAR(10) NOT NULL DEFAULT 'warm',
        score INT NOT NULL DEFAULT 0,
        assigned_to INT NULL,
        next_followup_at DATETIME NULL,
        last_contacted_at DATETIME NULL,
        lost_reason VARCHAR(255) NULL,
        partner_id INT NULL,
        proposal_id INT NULL,
        booking_id INT NULL,
        entity_id INT NULL,
        is_spam TINYINT(1) NOT NULL DEFAULT 0,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        UNIQUE KEY uq_lead_code (lead_code),
        UNIQUE KEY uq_source_ref (source_ref),
        KEY idx_stage (stage), KEY idx_assigned (assigned_to), KEY idx_next (next_followup_at),
        KEY idx_phone (phone), KEY idx_email (email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_activities (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL,
        type VARCHAR(30) NOT NULL,
        outcome VARCHAR(30) NULL,
        duration_sec INT NULL,
        remark TEXT NULL,
        meta TEXT NULL,
        user_id INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_lead (lead_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_followups (
        id INT AUTO_INCREMENT PRIMARY KEY,
        lead_id INT NOT NULL,
        type VARCHAR(20) NOT NULL DEFAULT 'call',
        due_at DATETIME NOT NULL,
        priority VARCHAR(10) NOT NULL DEFAULT 'normal',
        assigned_to INT NULL,
        remark TEXT NULL,
        status VARCHAR(15) NOT NULL DEFAULT 'pending',
        outcome VARCHAR(30) NULL,
        done_at DATETIME NULL,
        done_by INT NULL,
        created_by INT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_lead (lead_id), KEY idx_due (status, due_at), KEY idx_assigned (assigned_to, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Website enquiries already copied into leads (kept even if the lead is deleted later, so it is not copied again)
    $pdo->exec("CREATE TABLE IF NOT EXISTS lead_imports (
        source_ref VARCHAR(50) PRIMARY KEY,
        lead_id INT NULL,
        imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Phase 2: when the lead became / was linked to a client (proposals and bookings after this time belong to the lead)
    if (!$pdo->query("SHOW COLUMNS FROM leads LIKE 'converted_at'")->fetch()) {
        $pdo->exec("ALTER TABLE leads ADD COLUMN converted_at DATETIME NULL AFTER booking_id");
    }
    // First run only: give non-admin roles the default lead rights (view/add/edit, no delete).
    // Admin can change them later in Users > Permissions; this never runs again once any 'leads' row exists.
    if (!$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE module_key = 'leads'")->fetchColumn()) {
        $ins = $pdo->prepare("INSERT INTO role_permissions (role, module_key, can_view, can_add, can_edit, can_delete) VALUES (?, 'leads', 1, 1, 1, 0)");
        foreach (['manager', 'sales', 'staff'] as $role) $ins->execute([$role]);
    }
    $done = true;
}

/* ---------- who may do what ---------- */

function leadUserId(): int { return (int)($_SESSION['user_id'] ?? 0); }
function leadSeeAll(): bool { return in_array($_SESSION['user_role'] ?? '', ['admin', 'manager'], true); }
function leadCan(string $what): bool {
    switch ($what) {
        case 'view':   return canView('leads') || leadSeeAll();
        case 'add':    return canAdd('leads') || leadSeeAll();
        case 'edit':   return canEdit('leads') || leadSeeAll();
        case 'delete': return canDelete('leads');
        case 'assign': return leadSeeAll();
        case 'convert': return leadCan('edit') && (leadSeeAll() || canAdd('clients'));
    }
    return false;
}
/** SQL condition limiting rows to what the current user may see (alias l). */
function leadScopeSql(array &$params): string {
    if (leadSeeAll()) return '1=1';
    $params[] = leadUserId();
    $params[] = leadUserId();
    return '(l.assigned_to = ? OR l.created_by = ?)';
}
function leadFetch(PDO $pdo, int $id): array {
    $params = [$id];
    $scope = leadScopeSql($params);
    $st = $pdo->prepare("SELECT l.* FROM leads l WHERE l.id = ? AND $scope");
    $st->execute($params);
    $lead = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lead) throw new LeadError('Lead not found or you do not have access to it.');
    return $lead;
}

/* ---------- helpers ---------- */

function leadNormalizePhone(?string $p): ?string {
    $d = preg_replace('/\D+/', '', (string)$p);
    if ($d === '') return null;
    if (strlen($d) > 10 && (str_starts_with($d, '91') || str_starts_with($d, '0'))) $d = substr($d, -10);
    return $d;
}
function leadCleanDateTime(?string $v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    $t = strtotime(str_replace('T', ' ', $v));
    if ($t === false) throw new LeadError('Invalid date/time: ' . $v);
    return date('Y-m-d H:i:s', $t);
}
/** Automatic follow-up times stay inside calling hours: before 10 am -> 10 am, after 7 pm -> next day 10 am. */
function leadInCallingHours(int $ts): string {
    $h = (int)date('G', $ts);
    if ($h < 10) $ts = strtotime(date('Y-m-d 10:00:00', $ts));
    elseif ($h >= 19) $ts = strtotime(date('Y-m-d 10:00:00', strtotime('+1 day', $ts)));
    return date('Y-m-d H:i:s', $ts);
}

function leadLog(PDO $pdo, int $leadId, string $type, ?string $remark = null, array $extra = []): void {
    $st = $pdo->prepare("INSERT INTO lead_activities (lead_id, type, outcome, duration_sec, remark, meta, user_id) VALUES (?,?,?,?,?,?,?)");
    $st->execute([
        $leadId, $type, $extra['outcome'] ?? null, $extra['duration_sec'] ?? null,
        ($remark === null || $remark === '') ? null : $remark,
        !empty($extra['meta']) ? json_encode($extra['meta']) : null,
        leadUserId() ?: null,
    ]);
}
function leadUserName(PDO $pdo, ?int $id): ?string {
    if (!$id) return null;
    static $cache = [];
    if (!array_key_exists($id, $cache)) {
        $st = $pdo->prepare("SELECT name FROM users WHERE id = ?");
        $st->execute([$id]);
        $cache[$id] = $st->fetchColumn() ?: null;
    }
    return $cache[$id];
}

/** Earliest pending follow-up becomes leads.next_followup_at. */
function leadRefreshNextFollowup(PDO $pdo, int $leadId): void {
    $pdo->prepare("UPDATE leads SET next_followup_at = (SELECT MIN(due_at) FROM lead_followups WHERE lead_id = ? AND status = 'pending') WHERE id = ?")
        ->execute([$leadId, $leadId]);
}

/** 0–100. Source, temperature, budget, stage, recent contact, connected calls. */
function leadComputeScore(PDO $pdo, int $leadId): int {
    $st = $pdo->prepare("SELECT * FROM leads WHERE id = ?");
    $st->execute([$leadId]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l) return 0;
    if ($l['stage'] === 'won') $score = 100;
    elseif ($l['stage'] === 'lost' || $l['is_spam']) $score = 0;
    else {
        $score = ['referral' => 15, 'existing_client' => 15, 'phone_call' => 12, 'walk_in' => 12, 'whatsapp' => 10,
                  'meta_ads' => 8, 'google' => 8, 'website' => 6, 'other' => 5][$l['source']] ?? 5;
        $score += ['hot' => 25, 'warm' => 12, 'cold' => 0][$l['temperature']] ?? 0;
        $score += ['new' => 0, 'contacted' => 10, 'interested' => 20, 'proposal_sent' => 28, 'negotiation' => 35][$l['stage']] ?? 0;
        if ((float)$l['budget'] > 0) $score += (float)$l['budget'] >= 100000 ? 10 : 5;
        if (!empty($l['requirement']) || !empty($l['locations'])) $score += 3;
        if ($l['last_contacted_at'] && strtotime($l['last_contacted_at']) >= strtotime('-7 days')) $score += 5;
        $c = $pdo->prepare("SELECT COUNT(*) FROM lead_activities WHERE lead_id = ? AND type = 'call' AND outcome IN ('connected','interested','call_back_later')");
        $c->execute([$leadId]);
        $score += min(10, 4 * (int)$c->fetchColumn());
        $score = max(0, min(99, $score));
    }
    $pdo->prepare("UPDATE leads SET score = ? WHERE id = ?")->execute([$score, $leadId]);
    return $score;
}

/** Leads and clients that share this phone/email. */
function leadFindDuplicates(PDO $pdo, ?string $phone, ?string $email, int $exceptId = 0): array {
    $out = ['leads' => [], 'client' => null];
    $phone = leadNormalizePhone($phone);
    $email = strtolower(trim((string)$email));
    if (!$phone && $email === '') return $out;
    $cond = []; $p = [];
    if ($phone) { $cond[] = "RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = ? OR RIGHT(REGEXP_REPLACE(alt_phone, '[^0-9]', ''), 10) = ?"; $p[] = $phone; $p[] = $phone; }
    if ($email !== '') { $cond[] = "LOWER(email) = ?"; $p[] = $email; }
    $p[] = $exceptId;
    $st = $pdo->prepare("SELECT id, lead_code, name, phone, email, stage FROM leads WHERE (" . implode(' OR ', $cond) . ") AND id <> ? AND is_spam = 0 ORDER BY id DESC LIMIT 5");
    $st->execute($p);
    $out['leads'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $cond = []; $p = [];
    if ($phone) { $cond[] = "RIGHT(REGEXP_REPLACE(phone, '[^0-9]', ''), 10) = ?"; $p[] = $phone; }
    if ($email !== '') { $cond[] = "LOWER(email) = ?"; $p[] = $email; }
    $st = $pdo->prepare("SELECT id, name FROM partners WHERE type = 'client' AND (" . implode(' OR ', $cond) . ") LIMIT 1");
    $st->execute($p);
    $out['client'] = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    return $out;
}

/* ---------- writes ---------- */

const LEAD_EDITABLE = ['name', 'company', 'phone', 'alt_phone', 'email', 'city', 'district', 'state', 'source', 'source_detail',
                       'media_type', 'locations', 'budget', 'start_date', 'duration_days', 'requirement', 'temperature', 'assigned_to'];

/** Create (no id) or update a lead. Returns ['id', 'lead_code'] or ['duplicate' => true, ...]. */
function leadSave(PDO $pdo, array $in): array {
    $id = (int)($in['id'] ?? 0);
    $data = [];
    foreach (LEAD_EDITABLE as $f) {
        if (!array_key_exists($f, $in)) continue;
        $v = is_string($in[$f]) ? trim($in[$f]) : $in[$f];
        $data[$f] = ($v === '' ? null : $v);
    }
    $old = $id ? leadFetch($pdo, $id) : null;
    $merged = array_merge($old ?? [], $data);

    if (empty($merged['name'])) throw new LeadError('Name is required.');
    if (empty($merged['phone']) && empty($merged['email'])) throw new LeadError('Enter a phone number or an email.');
    if (!empty($merged['email']) && !filter_var($merged['email'], FILTER_VALIDATE_EMAIL)) throw new LeadError('Email is not valid.');
    if (!empty($merged['phone']) && strlen(leadNormalizePhone($merged['phone']) ?? '') < 10) throw new LeadError('Phone number must have 10 digits.');
    if (isset($data['source']) && !isset(LEAD_SOURCES[$data['source']])) throw new LeadError('Unknown source.');
    if (isset($data['temperature']) && !isset(LEAD_TEMPERATURES[$data['temperature']])) throw new LeadError('Unknown temperature.');
    if (array_key_exists('budget', $data) && $data['budget'] !== null) $data['budget'] = round((float)$data['budget'], 2);
    if (array_key_exists('duration_days', $data) && $data['duration_days'] !== null) $data['duration_days'] = max(0, (int)$data['duration_days']);
    if (array_key_exists('start_date', $data) && $data['start_date'] !== null) {
        $t = strtotime($data['start_date']);
        if ($t === false) throw new LeadError('Start date is not valid.');
        $data['start_date'] = date('Y-m-d', $t);
    }
    if (array_key_exists('assigned_to', $data)) {
        $data['assigned_to'] = $data['assigned_to'] ? (int)$data['assigned_to'] : null;
        $oldAssignee = $old ? ((int)$old['assigned_to'] ?: null) : null;
        if ($data['assigned_to'] !== $oldAssignee) {
            if (!leadCan('assign') && !(!$old && $data['assigned_to'] === leadUserId())) throw new LeadError('Only admin or manager can assign leads.');
            if ($data['assigned_to']) {
                $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ? AND status = 'active'");
                $u->execute([$data['assigned_to']]);
                if (!$u->fetchColumn()) throw new LeadError('Assigned user is not active.');
            }
        } else {
            unset($data['assigned_to']);
        }
    }

    if (empty($in['force'])) {
        $dup = leadFindDuplicates($pdo, $merged['phone'] ?? null, $merged['email'] ?? null, $id);
        $phoneOrEmailChanged = !$old || (isset($data['phone']) && leadNormalizePhone($data['phone']) !== leadNormalizePhone($old['phone']))
                                     || (isset($data['email']) && strtolower((string)$data['email']) !== strtolower((string)$old['email']));
        if ($phoneOrEmailChanged && ($dup['leads'] || $dup['client'])) {
            return ['duplicate' => true, 'duplicates' => $dup['leads'], 'client_match' => $dup['client'],
                    'message' => $dup['leads'] ? 'A lead with this phone/email already exists.' : 'This phone/email belongs to an existing client.'];
        }
    }

    $pdo->beginTransaction();
    try {
        if (!$old) {
            $data += ['source' => 'other', 'temperature' => 'warm'];
            if (!array_key_exists('assigned_to', $data)) $data['assigned_to'] = leadSeeAll() ? null : leadUserId();
            $data['created_by'] = leadUserId() ?: null;
            $data['entity_id'] = $_SESSION['active_entity_id'] ?? null;
            $cols = array_keys($data);
            $pdo->prepare("INSERT INTO leads (" . implode(',', $cols) . ") VALUES (" . rtrim(str_repeat('?,', count($cols)), ',') . ")")
                ->execute(array_values($data));
            $id = (int)$pdo->lastInsertId();
            $code = sprintf('L-%05d', $id);
            $pdo->prepare("UPDATE leads SET lead_code = ? WHERE id = ?")->execute([$code, $id]);
            leadLog($pdo, $id, 'created', null, ['meta' => ['source' => $data['source']]]);
            if (!empty($data['assigned_to'])) leadLog($pdo, $id, 'assigned', null, ['meta' => ['to' => $data['assigned_to'], 'to_name' => leadUserName($pdo, $data['assigned_to'])]]);
            // Every new lead starts with a first call due in 30 minutes
            $pdo->prepare("INSERT INTO lead_followups (lead_id, type, due_at, priority, assigned_to, remark, created_by) VALUES (?, 'call', ?, 'high', ?, 'First call: understand the requirement', ?)")
                ->execute([$id, leadInCallingHours(strtotime('+30 minutes')), $data['assigned_to'] ?? null, leadUserId() ?: null]);
            leadRefreshNextFollowup($pdo, $id);
        } else {
            $changes = [];
            foreach ($data as $f => $v) {
                if ((string)($old[$f] ?? '') !== (string)($v ?? '')) $changes[$f] = $v;
            }
            if ($changes) {
                $set = implode(', ', array_map(fn($f) => "$f = ?", array_keys($changes)));
                $pdo->prepare("UPDATE leads SET $set, updated_at = NOW() WHERE id = ?")->execute([...array_values($changes), $id]);
                if (array_key_exists('assigned_to', $changes)) {
                    leadLog($pdo, $id, 'assigned', null, ['meta' => ['from' => $old['assigned_to'], 'to' => $changes['assigned_to'], 'to_name' => leadUserName($pdo, $changes['assigned_to'])]]);
                    $pdo->prepare("UPDATE lead_followups SET assigned_to = ? WHERE lead_id = ? AND status = 'pending'")->execute([$changes['assigned_to'], $id]);
                    unset($changes['assigned_to']);
                }
                if ($changes) leadLog($pdo, $id, 'edit', null, ['meta' => ['fields' => array_keys($changes)]]);
            }
            $code = $old['lead_code'];
        }
        leadComputeScore($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['id' => $id, 'lead_code' => $code];
}

function leadChangeStage(PDO $pdo, int $id, string $stage, ?string $remark = null, ?string $lostReason = null, bool $fromRule = false): void {
    if (!isset(LEAD_STAGES[$stage])) throw new LeadError('Unknown stage.');
    $lead = leadFetch($pdo, $id);
    if ($lead['stage'] === $stage) return;
    if ($stage === 'lost' && trim((string)$lostReason) === '') throw new LeadError('Choose a reason for marking the lead lost.');
    if ($stage === 'won' && empty($lead['booking_id']) && ($_SESSION['user_role'] ?? '') !== 'admin') throw new LeadError('Only admin can mark a lead won without a booking.');
    $pdo->prepare("UPDATE leads SET stage = ?, lost_reason = ?, updated_at = NOW() WHERE id = ?")
        ->execute([$stage, $stage === 'lost' ? trim($lostReason) : null, $id]);
    if (in_array($stage, ['won', 'lost'], true)) {
        // Closed leads need no more follow-ups
        $pdo->prepare("UPDATE lead_followups SET status = 'cancelled', done_at = NOW(), done_by = ? WHERE lead_id = ? AND status = 'pending'")
            ->execute([leadUserId() ?: null, $id]);
        leadRefreshNextFollowup($pdo, $id);
    }
    leadLog($pdo, $id, 'stage_change', $remark, ['meta' => ['from' => $lead['stage'], 'to' => $stage, 'lost_reason' => $stage === 'lost' ? $lostReason : null, 'auto' => $fromRule]]);
    leadComputeScore($pdo, $id);
}

function leadAssign(PDO $pdo, array $ids, ?int $userId): int {
    if (!leadCan('assign')) throw new LeadError('Only admin or manager can assign leads.');
    $n = 0;
    foreach ($ids as $id) {
        $r = leadSave($pdo, ['id' => (int)$id, 'assigned_to' => $userId, 'force' => 1]);
        if ($r) $n++;
    }
    return $n;
}

function leadAddFollowup(PDO $pdo, int $leadId, array $in): int {
    $lead = leadFetch($pdo, $leadId);
    if (in_array($lead['stage'], ['won', 'lost'], true)) throw new LeadError('This lead is closed; reopen it before adding a follow-up.');
    $type = $in['type'] ?? 'call';
    if (!isset(LEAD_FOLLOWUP_TYPES[$type])) throw new LeadError('Unknown follow-up type.');
    $due = leadCleanDateTime($in['due_at'] ?? null);
    if (!$due) throw new LeadError('Choose the follow-up date and time.');
    $priority = isset(LEAD_PRIORITIES[$in['priority'] ?? '']) ? $in['priority'] : 'normal';
    $assignee = !empty($in['assigned_to']) ? (int)$in['assigned_to'] : ((int)$lead['assigned_to'] ?: (leadUserId() ?: null));
    if ($assignee !== ((int)$lead['assigned_to'] ?: null) && $assignee !== leadUserId() && !leadCan('assign')) throw new LeadError('You can assign follow-ups only to yourself.');
    $remark = trim((string)($in['remark'] ?? '')) ?: null;
    $pdo->prepare("INSERT INTO lead_followups (lead_id, type, due_at, priority, assigned_to, remark, created_by) VALUES (?,?,?,?,?,?,?)")
        ->execute([$leadId, $type, $due, $priority, $assignee, $remark, leadUserId() ?: null]);
    $fid = (int)$pdo->lastInsertId();
    leadLog($pdo, $leadId, 'followup_scheduled', $remark, ['meta' => ['followup_id' => $fid, 'type' => $type, 'due_at' => $due]]);
    leadRefreshNextFollowup($pdo, $leadId);
    return $fid;
}

function leadFetchFollowup(PDO $pdo, int $fid): array {
    $st = $pdo->prepare("SELECT * FROM lead_followups WHERE id = ?");
    $st->execute([$fid]);
    $f = $st->fetch(PDO::FETCH_ASSOC);
    if (!$f) throw new LeadError('Follow-up not found.');
    leadFetch($pdo, (int)$f['lead_id']); // access check
    return $f;
}

/** Close a follow-up: status done|cancelled. Optionally schedule the next one. */
function leadCloseFollowup(PDO $pdo, int $fid, string $status, ?string $outcome = null, ?string $remark = null, ?string $nextDue = null, ?string $nextType = null): ?int {
    $f = leadFetchFollowup($pdo, $fid);
    if ($f['status'] !== 'pending') throw new LeadError('This follow-up is already closed.');
    if ($outcome !== null && $outcome !== '' && !isset(LEAD_CALL_OUTCOMES[$outcome])) throw new LeadError('Unknown outcome.');
    $pdo->prepare("UPDATE lead_followups SET status = ?, outcome = ?, done_at = NOW(), done_by = ?, remark = CONCAT_WS(' | ', remark, ?) WHERE id = ?")
        ->execute([$status, $outcome ?: null, leadUserId() ?: null, $remark ?: null, $fid]);
    leadLog($pdo, (int)$f['lead_id'], $status === 'done' ? 'followup_done' : 'followup_cancelled', $remark, ['outcome' => $outcome ?: null, 'meta' => ['followup_id' => $fid, 'type' => $f['type']]]);
    $next = null;
    if ($nextDue) $next = leadAddFollowup($pdo, (int)$f['lead_id'], ['type' => $nextType ?: $f['type'], 'due_at' => $nextDue, 'priority' => $f['priority'], 'assigned_to' => $f['assigned_to']]);
    leadRefreshNextFollowup($pdo, (int)$f['lead_id']);
    return $next;
}

/**
 * Log a call result and apply the outcome rules:
 * closes the due call follow-up, moves stage forward, sets temperature, schedules the next follow-up.
 */
function leadLogCall(PDO $pdo, int $leadId, string $outcome, ?string $remark = null, ?int $durationSec = null, ?string $nextAt = null): array {
    if (!isset(LEAD_CALL_OUTCOMES[$outcome])) throw new LeadError('Choose a call result.');
    $rule = LEAD_CALL_OUTCOMES[$outcome];
    $lead = leadFetch($pdo, $leadId);
    $nextAt = leadCleanDateTime($nextAt);
    if ($rule['ask_time'] && !$nextAt) throw new LeadError('Pick when to call back.');

    $pdo->beginTransaction();
    try {
        leadLog($pdo, $leadId, 'call', $remark, ['outcome' => $outcome, 'duration_sec' => $durationSec ?: null]);
        $pdo->prepare("UPDATE leads SET last_contacted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$leadId]);

        // The earliest pending call follow-up that is already due (or due today) is now done
        $st = $pdo->prepare("SELECT id FROM lead_followups WHERE lead_id = ? AND status = 'pending' AND type = 'call' AND due_at <= CONCAT(CURDATE(), ' 23:59:59') ORDER BY due_at LIMIT 1");
        $st->execute([$leadId]);
        if ($fid = $st->fetchColumn()) {
            $pdo->prepare("UPDATE lead_followups SET status = 'done', outcome = ?, done_at = NOW(), done_by = ? WHERE id = ?")
                ->execute([$outcome, leadUserId() ?: null, $fid]);
        }

        $changes = [];
        if ($rule['temperature'] && $lead['temperature'] !== $rule['temperature']) {
            $pdo->prepare("UPDATE leads SET temperature = ? WHERE id = ?")->execute([$rule['temperature'], $leadId]);
            $changes['temperature'] = $rule['temperature'];
        }
        $closed = in_array($lead['stage'], ['won', 'lost'], true);
        if ($rule['stage'] && !$closed && LEAD_STAGE_ORDER[$rule['stage']] > LEAD_STAGE_ORDER[$lead['stage']]) {
            leadChangeStage($pdo, $leadId, $rule['stage'], null, null, true);
            $changes['stage'] = $rule['stage'];
        }

        $followup = null;
        if (!$closed && ($nextAt || $rule['after_minutes'])) {
            $due = $nextAt ?: leadInCallingHours(strtotime('+' . $rule['after_minutes'] . ' minutes'));
            $fid = leadAddFollowup($pdo, $leadId, ['type' => 'call', 'due_at' => $due, 'priority' => $outcome === 'interested' ? 'high' : 'normal',
                                                   'remark' => 'After call: ' . $rule['label']]);
            $followup = ['id' => $fid, 'type' => 'call', 'due_at' => $due];
        }
        leadRefreshNextFollowup($pdo, $leadId);
        leadComputeScore($pdo, $leadId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $suggest = in_array($outcome, ['not_interested', 'wrong_number'], true) && !$closed ? 'mark_lost' : null;
    return ['changes' => $changes, 'followup_created' => $followup, 'suggest' => $suggest];
}

function leadLogContact(PDO $pdo, int $leadId, string $channel, ?string $remark): void {
    if (!in_array($channel, ['whatsapp', 'email', 'note'], true)) throw new LeadError('Unknown channel.');
    leadFetch($pdo, $leadId);
    if ($channel === 'note' && trim((string)$remark) === '') throw new LeadError('Write the note first.');
    leadLog($pdo, $leadId, $channel, $remark);
    if ($channel !== 'note') {
        $pdo->prepare("UPDATE leads SET last_contacted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$leadId]);
        leadComputeScore($pdo, $leadId);
    }
}

function leadSetSpam(PDO $pdo, array $ids, bool $spam): int {
    $n = 0;
    foreach ($ids as $id) {
        $lead = leadFetch($pdo, (int)$id);
        if ((bool)$lead['is_spam'] === $spam) continue;
        $pdo->prepare("UPDATE leads SET is_spam = ?, updated_at = NOW() WHERE id = ?")->execute([$spam ? 1 : 0, $lead['id']]);
        if ($spam) $pdo->prepare("UPDATE lead_followups SET status = 'cancelled', done_at = NOW() WHERE lead_id = ? AND status = 'pending'")->execute([$lead['id']]);
        leadLog($pdo, (int)$lead['id'], $spam ? 'marked_spam' : 'unmarked_spam');
        leadRefreshNextFollowup($pdo, (int)$lead['id']);
        leadComputeScore($pdo, (int)$lead['id']);
        $n++;
    }
    return $n;
}

function leadDelete(PDO $pdo, array $ids): int {
    if (!leadCan('delete')) throw new LeadError('You do not have permission to delete leads.');
    require_once __DIR__ . '/trash_helper.php';
    $n = 0;
    foreach ($ids as $id) {
        $lead = leadFetch($pdo, (int)$id);
        move_row_to_trash($pdo, 'leads', 'id', (int)$lead['id'], leadUserId() ?: null, 'Lead deleted');
        $pdo->prepare("DELETE FROM leads WHERE id = ?")->execute([$lead['id']]); // in case the helper only copied it
        $pdo->prepare("UPDATE lead_followups SET status = 'cancelled', done_at = NOW() WHERE lead_id = ? AND status = 'pending'")->execute([$lead['id']]);
        $n++;
        if (function_exists('logActivity')) logActivity('delete_lead', 'leads', (int)$lead['id'], 'Deleted lead ' . $lead['lead_code']);
    }
    return $n;
}

/* ---------- website enquiries → leads ---------- */

/** True when a website enquiry looks like spam (random strings, links, SEO pitches). */
function leadLooksLikeSpam(array $r): bool {
    $text = trim(($r['subject'] ?? '') . ' ' . ($r['message'] ?? ''));
    $name = trim($r['name'] ?? '');
    if (preg_match('#https?://|www\.|\[url|<a\s#i', $text)) return true;
    if (preg_match('/\b(seo|backlink|rank(ing)? your|guest post|crypto|bitcoin|casino|loan offer|web ?design services|subscription fees|autopilot|lead generation service|unsubscribe)\b/i', $text)) return true;
    // random tokens like "NARETGR324795NEYRTHYT" / "uEYzKCxAJNHdMLOSlYfNZy"
    foreach ([$name, $r['subject'] ?? '', $r['message'] ?? ''] as $s) {
        if (preg_match('/\b[A-Za-z]*\d{4,}[A-Za-z]{3,}\b|\b(?=[A-Za-z]{15,}\b)(?:[a-z]+[A-Z]+){3,}[A-Za-z]*\b/', $s)) return true;
        if (preg_match('/^[A-Z0-9]{12,}$/', str_replace(' ', '', $s)) && preg_match('/\d/', $s)) return true;
    }
    $phone = leadNormalizePhone($r['phone'] ?? '');
    if ($phone !== null && !preg_match('/^[6-9]\d{9}$/', $phone)) return true; // not an Indian mobile
    return false;
}

/** Copies website enquiries (contact_leads) that are not in leads yet. Idempotent. Returns count added. */
function leadImportWebsiteEnquiries(PDO $pdo): int {
    leadEnsureSchema($pdo);
    try {
        $rows = $pdo->query("SELECT c.* FROM contact_leads c LEFT JOIN lead_imports li ON li.source_ref = CONCAT('contact_leads:', c.id) WHERE li.source_ref IS NULL ORDER BY c.id LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return 0; // no contact_leads table on this server
    }
    $n = 0;
    $ins = $pdo->prepare("INSERT IGNORE INTO leads (name, phone, email, source, source_detail, source_ref, requirement, stage, temperature, is_spam, created_at, entity_id)
                          VALUES (?, ?, ?, 'website', ?, ?, ?, ?, 'warm', ?, ?, ?)");
    foreach ($rows as $r) {
        $spam = leadLooksLikeSpam($r);
        $stage = ['contacted' => 'contacted', 'closed' => 'lost'][$r['status'] ?? ''] ?? 'new';
        $req = trim((($r['subject'] ?? '') !== '' ? 'Subject: ' . $r['subject'] . "\n" : '') . ($r['message'] ?? ''));
        $ins->execute([
            mb_substr(trim($r['name'] ?: 'Website visitor'), 0, 150), $r['phone'] ?: null, $r['email'] ?: null,
            'Website contact form', 'contact_leads:' . $r['id'], $req ?: null, $stage, $spam ? 1 : 0,
            $r['created_at'] ?: date('Y-m-d H:i:s'), null,
        ]);
        if (!$ins->rowCount()) { $pdo->prepare("INSERT IGNORE INTO lead_imports (source_ref) VALUES (?)")->execute(['contact_leads:' . $r['id']]); continue; }
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT IGNORE INTO lead_imports (source_ref, lead_id) VALUES (?, ?)")->execute(['contact_leads:' . $r['id'], $id]);
        $pdo->prepare("UPDATE leads SET lead_code = ?, lost_reason = ? WHERE id = ?")->execute([sprintf('L-%05d', $id), $stage === 'lost' ? 'Closed in old enquiries' : null, $id]);
        $pdo->prepare("INSERT INTO lead_activities (lead_id, type, remark, meta, created_at) VALUES (?, 'created', ?, ?, ?)")
            ->execute([$id, $spam ? 'Website enquiry (looks like spam)' : 'Website enquiry', json_encode(['source' => 'website', 'contact_lead_id' => (int)$r['id']]), $r['created_at'] ?: date('Y-m-d H:i:s')]);
        if (!$spam && $stage === 'new') {
            $pdo->prepare("INSERT INTO lead_followups (lead_id, type, due_at, priority, remark) VALUES (?, 'call', ?, 'high', 'First call: website enquiry')")
                ->execute([$id, leadInCallingHours(max(time(), strtotime(($r['created_at'] ?: 'now') . ' +30 minutes')))]);
            leadRefreshNextFollowup($pdo, $id);
        }
        leadComputeScore($pdo, $id);
        $n++;
    }
    return $n;
}

/* ---------- reads ---------- */

function leadDecorate(PDO $pdo, array $l): array {
    $l['id'] = (int)$l['id'];
    $l['score'] = (int)$l['score'];
    $l['is_spam'] = (int)$l['is_spam'];
    $l['stage_label'] = LEAD_STAGES[$l['stage']]['label'] ?? $l['stage'];
    $l['stage_color'] = LEAD_STAGES[$l['stage']]['color'] ?? '#64748b';
    $l['source_label'] = LEAD_SOURCES[$l['source']] ?? $l['source'];
    $l['temperature_label'] = LEAD_TEMPERATURES[$l['temperature']] ?? $l['temperature'];
    $l['assigned_name'] = leadUserName($pdo, $l['assigned_to'] ? (int)$l['assigned_to'] : null);
    $l['next_followup_overdue'] = $l['next_followup_at'] && strtotime($l['next_followup_at']) < time();
    $l['phone_digits'] = leadNormalizePhone($l['phone']);
    return $l;
}

/** Filters: stage, temperature, chip, q, source, assigned_to, from, to, sort, page, per_page. */
function leadList(PDO $pdo, array $f): array {
    $params = [];
    $where = [leadScopeSql($params)];
    $chip = $f['chip'] ?? '';
    $where[] = $chip === 'spam' ? 'l.is_spam = 1' : 'l.is_spam = 0';
    if (!empty($f['temperature']) && isset(LEAD_TEMPERATURES[$f['temperature']])) { $where[] = 'l.temperature = ?'; $params[] = $f['temperature']; }
    if (!empty($f['source']) && isset(LEAD_SOURCES[$f['source']])) { $where[] = 'l.source = ?'; $params[] = $f['source']; }
    if (isset($f['assigned_to']) && $f['assigned_to'] !== '') {
        if ($f['assigned_to'] === 'none') $where[] = 'l.assigned_to IS NULL';
        else { $where[] = 'l.assigned_to = ?'; $params[] = (int)$f['assigned_to']; }
    }
    if (!empty($f['from'])) { $where[] = 'l.created_at >= ?'; $params[] = date('Y-m-d 00:00:00', strtotime($f['from'])); }
    if (!empty($f['to']))   { $where[] = 'l.created_at <= ?'; $params[] = date('Y-m-d 23:59:59', strtotime($f['to'])); }
    if (($q = trim((string)($f['q'] ?? ''))) !== '') {
        $like = '%' . $q . '%';
        $digits = preg_replace('/\D+/', '', $q);
        $cond = 'l.name LIKE ? OR l.company LIKE ? OR l.email LIKE ? OR l.lead_code LIKE ? OR l.city LIKE ?';
        array_push($params, $like, $like, $like, $like, $like);
        if (strlen($digits) >= 4) { $cond .= " OR REGEXP_REPLACE(l.phone, '[^0-9]', '') LIKE ?"; $params[] = '%' . $digits . '%'; }
        $where[] = "($cond)";
    }
    $chipSql = [
        'today'      => "l.next_followup_at BETWEEN CONCAT(CURDATE(), ' 00:00:00') AND CONCAT(CURDATE(), ' 23:59:59')",
        'overdue'    => "l.next_followup_at < NOW()",
        'upcoming'   => "l.next_followup_at > CONCAT(CURDATE(), ' 23:59:59')",
        'unassigned' => "l.assigned_to IS NULL",
        'mine'       => "l.assigned_to = " . leadUserId(),
        'hot'        => "l.temperature = 'hot'",
    ];
    $open = "l.stage NOT IN ('won','lost')";
    $baseWhere = implode(' AND ', $where);
    $baseParams = $params;

    // counts per stage (before the stage filter) and per chip (open leads, before the chip filter)
    $st = $pdo->prepare("SELECT l.stage, COUNT(*) FROM leads l WHERE $baseWhere" . ($chip && isset($chipSql[$chip]) ? " AND " . $chipSql[$chip] . (in_array($chip, ['today', 'overdue', 'upcoming'], true) ? " AND $open" : '') : '') . " GROUP BY l.stage");
    $st->execute($baseParams);
    $stageCounts = array_fill_keys(array_keys(LEAD_STAGES), 0);
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) if (isset($stageCounts[$k])) $stageCounts[$k] = (int)$v;
    $stageCounts = ['all' => array_sum($stageCounts)] + $stageCounts;

    $chipWhere = array_filter($where, fn($w) => $w !== 'l.is_spam = 1' && $w !== 'l.is_spam = 0');
    $chipBase = implode(' AND ', $chipWhere);
    $sel = [];
    foreach ($chipSql as $k => $sql) $sel[] = "COALESCE(SUM(l.is_spam = 0 AND ($sql) AND $open), 0) AS `$k`"; // chips count open leads only
    $sel[] = "COALESCE(SUM(l.is_spam = 1), 0) AS `spam`";
    $st = $pdo->prepare("SELECT " . implode(', ', $sel) . " FROM leads l WHERE $chipBase");
    $st->execute($baseParams);
    $chipCounts = array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);

    if ($chip && isset($chipSql[$chip])) {
        $where[] = $chipSql[$chip];
        if (in_array($chip, ['today', 'overdue', 'upcoming'], true)) $where[] = $open;
    }
    if (!empty($f['stage']) && isset(LEAD_STAGES[$f['stage']])) { $where[] = 'l.stage = ?'; $params[] = $f['stage']; }
    $whereSql = implode(' AND ', $where);

    $st = $pdo->prepare("SELECT COUNT(*) FROM leads l WHERE $whereSql");
    $st->execute($params);
    $total = (int)$st->fetchColumn();

    $order = [
        'next_followup' => 'l.next_followup_at IS NULL, l.next_followup_at ASC, l.id DESC',
        'score'         => 'l.score DESC, l.id DESC',
        'recent'        => 'l.created_at DESC, l.id DESC',
        'updated'       => 'COALESCE(l.updated_at, l.created_at) DESC, l.id DESC',
    ][$f['sort'] ?? ''] ?? 'l.created_at DESC, l.id DESC';
    $perPage = max(1, min(200, (int)($f['per_page'] ?? 25)));
    $page = max(1, (int)($f['page'] ?? 1));
    $limit = !empty($f['all_rows']) ? '' : ' LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage);
    $st = $pdo->prepare("SELECT l.id, l.lead_code, l.name, l.company, l.phone, l.email, l.city, l.source, l.source_detail, l.stage, l.temperature, l.score,
                                l.assigned_to, l.next_followup_at, l.last_contacted_at, l.created_at, l.partner_id, l.proposal_id, l.booking_id, l.is_spam,
                                l.requirement, l.budget, l.media_type
                         FROM leads l WHERE $whereSql ORDER BY $order$limit");
    $st->execute($params);
    $rows = array_map(fn($r) => leadDecorate($pdo, $r), $st->fetchAll(PDO::FETCH_ASSOC));
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'stage_counts' => $stageCounts, 'chip_counts' => $chipCounts];
}

function leadDetail(PDO $pdo, int $id): array {
    leadFetch($pdo, $id); // access check before syncing
    leadSyncLinks($pdo, $id);
    $lead = leadDecorate($pdo, leadFetch($pdo, $id));
    $lead['created_by_name'] = leadUserName($pdo, $lead['created_by'] ? (int)$lead['created_by'] : null);
    $lead['partner_name'] = $lead['proposal_number'] = $lead['booking_number'] = null;
    if ($lead['partner_id']) { $s = $pdo->prepare("SELECT name FROM partners WHERE id = ?"); $s->execute([$lead['partner_id']]); $lead['partner_name'] = $s->fetchColumn() ?: null; }
    if ($lead['proposal_id']) { $s = $pdo->prepare("SELECT proposal_number FROM proposals WHERE id = ?"); $s->execute([$lead['proposal_id']]); $lead['proposal_number'] = $s->fetchColumn() ?: null; }
    if ($lead['booking_id']) { $s = $pdo->prepare("SELECT booking_number FROM bookings WHERE id = ?"); $s->execute([$lead['booking_id']]); $lead['booking_number'] = $s->fetchColumn() ?: null; }

    $st = $pdo->prepare("SELECT * FROM lead_activities WHERE lead_id = ? ORDER BY created_at DESC, id DESC");
    $st->execute([$id]);
    $activities = array_map(function ($a) use ($pdo) {
        $a['id'] = (int)$a['id'];
        $a['meta'] = $a['meta'] ? json_decode($a['meta'], true) : null;
        $a['outcome_label'] = $a['outcome'] ? (LEAD_CALL_OUTCOMES[$a['outcome']]['label'] ?? $a['outcome']) : null;
        $a['user_name'] = leadUserName($pdo, $a['user_id'] ? (int)$a['user_id'] : null) ?? 'System';
        return $a;
    }, $st->fetchAll(PDO::FETCH_ASSOC));

    $st = $pdo->prepare("SELECT * FROM lead_followups WHERE lead_id = ? ORDER BY status = 'pending' DESC, CASE WHEN status = 'pending' THEN due_at END ASC, due_at DESC");
    $st->execute([$id]);
    $followups = array_map(function ($f) use ($pdo) {
        $f['id'] = (int)$f['id'];
        $f['type_label'] = LEAD_FOLLOWUP_TYPES[$f['type']] ?? $f['type'];
        $f['assigned_name'] = leadUserName($pdo, $f['assigned_to'] ? (int)$f['assigned_to'] : null);
        $f['done_by_name'] = leadUserName($pdo, $f['done_by'] ? (int)$f['done_by'] : null);
        $f['outcome_label'] = $f['outcome'] ? (LEAD_CALL_OUTCOMES[$f['outcome']]['label'] ?? $f['outcome']) : null;
        $f['is_overdue'] = $f['status'] === 'pending' && strtotime($f['due_at']) < time();
        return $f;
    }, $st->fetchAll(PDO::FETCH_ASSOC));
    $next = null;
    foreach ($followups as $f) if ($f['status'] === 'pending') { $next = $f; break; }

    $dup = leadFindDuplicates($pdo, $lead['phone'], $lead['email'], $id);
    $calls = array_values(array_filter($activities, fn($a) => $a['type'] === 'call'));
    $lead['proposal_create_url'] = leadProposalUrl($lead);
    return ['lead' => $lead, 'activities' => $activities, 'followups' => $followups, 'next_followup' => $next,
            'related' => leadRelated($pdo, $lead),
            'call_stats' => ['total' => count($calls), 'reached' => count(array_filter($calls, fn($a) => in_array($a['outcome'], LEAD_REACHED_OUTCOMES, true)))],
            'duplicates' => $dup['leads'], 'client_match' => $dup['client']];
}

function leadMeta(PDO $pdo): array {
    $users = $pdo->query("SELECT id, name, role FROM users WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $outcomes = [];
    foreach (LEAD_CALL_OUTCOMES as $k => $o) $outcomes[] = ['key' => $k] + $o;
    $stages = [];
    foreach (LEAD_STAGES as $k => $s) $stages[] = ['key' => $k] + $s;
    $kv = fn($arr) => array_map(fn($k, $v) => ['key' => $k, 'label' => $v], array_keys($arr), $arr);
    return [
        'stages' => $stages, 'sources' => $kv(LEAD_SOURCES), 'temperatures' => $kv(LEAD_TEMPERATURES),
        'outcomes' => $outcomes, 'followup_types' => $kv(LEAD_FOLLOWUP_TYPES), 'priorities' => $kv(LEAD_PRIORITIES),
        'lost_reasons' => LEAD_LOST_REASONS, 'users' => $users, 'me' => leadUserId(),
        'can' => ['add' => leadCan('add'), 'edit' => leadCan('edit'), 'delete' => leadCan('delete'), 'assign' => leadCan('assign'), 'see_all' => leadSeeAll(),
                  'convert' => leadCan('convert'), 'create_proposal' => leadSeeAll() || canAdd('proposals')],
    ];
}


/* ================= Phase 2: conversion, auto-linking, follow-up lists, counts, board ================= */

/**
 * Make the lead a client: create a new client (partners.type = 'client') or link an existing one.
 * $in: mode (new|existing), partner_id (existing), and for new: name, contact_person, phone, email, gstin, address,
 *      city, district, state, pincode, force (1 = create even if a similar client exists).
 */
function leadConvertToClient(PDO $pdo, int $leadId, array $in): array {
    if (!leadCan('convert')) throw new LeadError('You do not have permission to create clients.');
    $lead = leadFetch($pdo, $leadId);
    if (!empty($lead['partner_id'])) throw new LeadError('This lead is already linked to a client.');
    $mode = ($in['mode'] ?? 'new') === 'existing' ? 'existing' : 'new';

    if ($mode === 'existing') {
        $st = $pdo->prepare("SELECT id, name FROM partners WHERE id = ? AND type = 'client'");
        $st->execute([(int)($in['partner_id'] ?? 0)]);
        $client = $st->fetch(PDO::FETCH_ASSOC);
        if (!$client) throw new LeadError('Choose an existing client.');
    } else {
        $t = function ($k, $def = null) use ($in) { $v = trim((string)($in[$k] ?? '')); return $v !== '' ? $v : $def; };
        $name = $t('name', $lead['company'] ?: $lead['name']);
        if (!$name) throw new LeadError('Client name is required.');
        $gstin = strtoupper((string)$t('gstin', ''));
        if ($gstin !== '' && !preg_match('/^[0-9]{2}[A-Z0-9]{13}$/', $gstin)) throw new LeadError('GSTIN must be 15 characters.');
        $phone = $t('phone', $lead['phone']);
        $email = $t('email', $lead['email']);
        if ($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new LeadError('Email is not valid.');
        if (empty($in['force'])) {
            $dup = leadFindDuplicates($pdo, $phone, $email, $leadId);
            if ($dup['client']) {
                return ['duplicate' => true, 'client_match' => $dup['client'],
                        'message' => 'A client with this phone/email already exists: ' . $dup['client']['name'] . '. Link it instead, or create anyway.'];
            }
            $st = $pdo->prepare("SELECT id, name FROM partners WHERE type = 'client' AND LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
            $st->execute([$name]);
            if ($same = $st->fetch(PDO::FETCH_ASSOC)) {
                return ['duplicate' => true, 'client_match' => $same,
                        'message' => 'A client named ' . $same['name'] . ' already exists. Link it instead, or create anyway.'];
            }
        }
        $address = $t('address');
        $pdo->prepare("INSERT INTO partners (type, name, contact_person, phone, email, gstin, address, billing_address, city, district, state, pincode, status, created_at)
                       VALUES ('client', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', NOW())")
            ->execute([$name, $t('contact_person', $lead['name']), $phone, $email, $gstin ?: null, $address, $address,
                       $t('city', $lead['city']), $t('district', $lead['district']), $t('state', $lead['state']), $t('pincode')]);
        $client = ['id' => (int)$pdo->lastInsertId(), 'name' => $name];
        if (function_exists('logActivity')) logActivity('create_client', 'partners', $client['id'], 'Client created from lead ' . $lead['lead_code']);
    }

    $pdo->prepare("UPDATE leads SET partner_id = ?, converted_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$client['id'], $leadId]);
    leadLog($pdo, $leadId, 'converted', null, ['meta' => ['partner_id' => (int)$client['id'], 'partner_name' => $client['name'], 'mode' => $mode]]);
    leadComputeScore($pdo, $leadId);
    $lead = leadFetch($pdo, $leadId);
    return ['partner_id' => (int)$client['id'], 'partner_name' => $client['name'], 'proposal_create_url' => leadProposalUrl($lead)];
}

/** Link to the proposal page for this lead's client (create.php preselects the client from ?client_id=). */
function leadProposalUrl(array $lead): ?string {
    if (empty($lead['partner_id'])) return null;
    $q = ['client_id' => (int)$lead['partner_id'], 'lead_id' => (int)$lead['id']];
    $campaign = trim((string)($lead['company'] ?: $lead['name']));
    if ($campaign !== '') $q['campaign'] = $campaign;
    return 'modules/proposals/create.php?' . http_build_query($q);
}

/**
 * Picks up the client's first proposal and booking made after the lead was converted and moves the stage:
 * proposal found -> proposal_sent, booking found -> won. Runs when a lead is opened and when lists load.
 * $leadId null = every converted lead that still misses a link (not lost, not spam).
 */
function leadSyncLinks(PDO $pdo, ?int $leadId = null): int {
    $sql = "SELECT id, partner_id, proposal_id, booking_id, stage, converted_at FROM leads
            WHERE partner_id IS NOT NULL AND is_spam = 0 AND (proposal_id IS NULL OR booking_id IS NULL)" . ($leadId ? " AND id = ?" : " AND stage <> 'lost'");
    $st = $pdo->prepare($sql);
    $st->execute($leadId ? [$leadId] : []);
    $changed = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $since = $l['converted_at'] ?: '1970-01-01';
        $touched = false;
        if (empty($l['proposal_id'])) {
            $q = $pdo->prepare("SELECT id, proposal_number FROM proposals WHERE client_id = ? AND created_at >= ? ORDER BY id ASC LIMIT 1");
            $q->execute([$l['partner_id'], $since]);
            if ($p = $q->fetch(PDO::FETCH_ASSOC)) {
                $pdo->prepare("UPDATE leads SET proposal_id = ?, updated_at = NOW() WHERE id = ?")->execute([$p['id'], $l['id']]);
                $pdo->prepare("INSERT INTO lead_activities (lead_id, type, remark, meta) VALUES (?, 'proposal', ?, ?)")
                    ->execute([$l['id'], 'Proposal ' . $p['proposal_number'] . ' created', json_encode(['proposal_id' => (int)$p['id'], 'auto' => true])]);
                $l['proposal_id'] = $p['id'];
                if ($l['stage'] !== 'lost' && LEAD_STAGE_ORDER[$l['stage']] < LEAD_STAGE_ORDER['proposal_sent']) {
                    $pdo->prepare("UPDATE leads SET stage = 'proposal_sent' WHERE id = ?")->execute([$l['id']]);
                    $pdo->prepare("INSERT INTO lead_activities (lead_id, type, meta) VALUES (?, 'stage_change', ?)")
                        ->execute([$l['id'], json_encode(['from' => $l['stage'], 'to' => 'proposal_sent', 'auto' => true])]);
                    $l['stage'] = 'proposal_sent';
                }
                $touched = true;
            }
        }
        if (empty($l['booking_id'])) {
            $q = $pdo->prepare("SELECT id, booking_number FROM bookings WHERE status <> 'cancelled' AND created_at >= ?
                                AND (client_id = ? OR (proposal_id IS NOT NULL AND proposal_id = ?)) ORDER BY id ASC LIMIT 1");
            $q->execute([$since, $l['partner_id'], (int)$l['proposal_id']]);
            if ($b = $q->fetch(PDO::FETCH_ASSOC)) {
                $pdo->prepare("UPDATE leads SET booking_id = ?, updated_at = NOW() WHERE id = ?")->execute([$b['id'], $l['id']]);
                $pdo->prepare("INSERT INTO lead_activities (lead_id, type, remark, meta) VALUES (?, 'booking', ?, ?)")
                    ->execute([$l['id'], 'Booking ' . $b['booking_number'] . ' created', json_encode(['booking_id' => (int)$b['id'], 'auto' => true])]);
                if ($l['stage'] !== 'won') {
                    $pdo->prepare("UPDATE leads SET stage = 'won', lost_reason = NULL WHERE id = ?")->execute([$l['id']]);
                    $pdo->prepare("UPDATE lead_followups SET status = 'cancelled', done_at = NOW() WHERE lead_id = ? AND status = 'pending'")->execute([$l['id']]);
                    $pdo->prepare("INSERT INTO lead_activities (lead_id, type, meta) VALUES (?, 'stage_change', ?)")
                        ->execute([$l['id'], json_encode(['from' => $l['stage'], 'to' => 'won', 'auto' => true])]);
                    leadRefreshNextFollowup($pdo, (int)$l['id']);
                }
                $touched = true;
            }
        }
        if ($touched) { leadComputeScore($pdo, (int)$l['id']); $changed++; }
    }
    return $changed;
}

/** The client's proposals, bookings and invoices since the lead was converted (for the lead page tabs). */
function leadRelated(PDO $pdo, array $lead): array {
    $out = ['proposals' => [], 'bookings' => [], 'invoices' => []];
    if (empty($lead['partner_id'])) return $out;
    $since = $lead['converted_at'] ?: '1970-01-01';
    $st = $pdo->prepare("SELECT id, proposal_number, campaign_name, grand_total, status, approval_status, created_at FROM proposals WHERE client_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 20");
    $st->execute([$lead['partner_id'], $since]);
    $out['proposals'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $st = $pdo->prepare("SELECT id, booking_number, campaign_name, start_date, end_date, grand_total, status, created_at FROM bookings WHERE client_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 20");
    $st->execute([$lead['partner_id'], $since]);
    $out['bookings'] = $st->fetchAll(PDO::FETCH_ASSOC);
    $qtn = $pdo->query("SHOW COLUMNS FROM invoices LIKE 'is_quotation'")->fetch() ? 'i.is_quotation' : '0';
    $st = $pdo->prepare("SELECT i.id, i.invoice_number, i.type, $qtn AS is_quotation, i.sub_total, i.total_amount, i.payment_status, i.approval_status,
                                COALESCE(i.invoice_date, DATE(i.created_at)) AS invoice_date, i.booking_id
                         FROM invoices i JOIN bookings b ON b.id = i.booking_id WHERE b.client_id = ? AND b.created_at >= ? ORDER BY i.id DESC LIMIT 20");
    $st->execute([$lead['partner_id'], $since]);
    $out['invoices'] = $st->fetchAll(PDO::FETCH_ASSOC);
    return $out;
}

/**
 * Follow-ups across leads. $f: scope (today|overdue|upcoming|done|all; default today), assigned_to (user id | 'mine' | ''),
 * type, q, page, per_page. today/overdue/upcoming are pending only; done = done + cancelled.
 */
function leadFollowupList(PDO $pdo, array $f): array {
    $params = [];
    $scopeSql = leadScopeSql($params);
    // Non-admins also see follow-ups assigned to them on someone else's lead
    if (!leadSeeAll()) { $scopeSql = "($scopeSql OR fu.assigned_to = ?)"; $params[] = leadUserId(); }
    $where = [$scopeSql, 'l.is_spam = 0'];
    $now = date('Y-m-d H:i:s'); $todayEnd = date('Y-m-d 23:59:59');
    // today = still due later today; anything already past its time is in overdue only (same as leadCounts)
    $scopes = [
        'today'    => ["fu.status = 'pending' AND fu.due_at >= ? AND fu.due_at <= ?", [$now, $todayEnd]],
        'overdue'  => ["fu.status = 'pending' AND fu.due_at < ?", [date('Y-m-d H:i:s')]],
        'upcoming' => ["fu.status = 'pending' AND fu.due_at > ?", [$todayEnd]],
        'done'     => ["fu.status IN ('done','cancelled')", []],
        'all'      => ['1=1', []],
    ];
    $assigned = (string)($f['assigned_to'] ?? '');
    if ($assigned === 'mine') { $where[] = 'fu.assigned_to = ?'; $params[] = leadUserId(); }
    elseif ($assigned !== '' && leadSeeAll()) { $where[] = 'fu.assigned_to = ?'; $params[] = (int)$assigned; }
    if (!empty($f['type']) && isset(LEAD_FOLLOWUP_TYPES[$f['type']])) { $where[] = 'fu.type = ?'; $params[] = $f['type']; }
    if (($q = trim((string)($f['q'] ?? ''))) !== '') {
        $where[] = '(l.name LIKE ? OR l.company LIKE ? OR l.lead_code LIKE ? OR l.phone LIKE ?)';
        array_push($params, "%$q%", "%$q%", "%$q%", "%$q%");
    }
    $base = 'FROM lead_followups fu JOIN leads l ON l.id = fu.lead_id WHERE ' . implode(' AND ', $where);

    $counts = [];
    foreach (['today', 'overdue', 'upcoming', 'done'] as $k) {
        $st = $pdo->prepare("SELECT COUNT(*) $base AND " . $scopes[$k][0]);
        $st->execute(array_merge($params, $scopes[$k][1]));
        $counts[$k] = (int)$st->fetchColumn();
    }
    $scope = isset($scopes[$f['scope'] ?? '']) ? $f['scope'] : 'today';
    $perPage = max(1, min(200, (int)($f['per_page'] ?? 50)));
    $page = max(1, (int)($f['page'] ?? 1));
    $order = $scope === 'done' ? 'fu.done_at DESC, fu.id DESC' : 'fu.due_at ASC, fu.id ASC';
    $st = $pdo->prepare("SELECT COUNT(*) $base AND " . $scopes[$scope][0]);
    $st->execute(array_merge($params, $scopes[$scope][1]));
    $total = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT fu.*, l.lead_code, l.name AS lead_name, l.company, l.phone, l.stage, l.temperature
                         $base AND " . $scopes[$scope][0] . " ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
    $st->execute(array_merge($params, $scopes[$scope][1]));
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'id' => (int)$r['id'], 'lead_id' => (int)$r['lead_id'], 'lead_code' => $r['lead_code'], 'lead_name' => $r['lead_name'],
            'company' => $r['company'], 'phone' => $r['phone'], 'phone_digits' => leadNormalizePhone($r['phone']),
            'stage' => $r['stage'], 'stage_label' => LEAD_STAGES[$r['stage']]['label'] ?? $r['stage'], 'stage_color' => LEAD_STAGES[$r['stage']]['color'] ?? '#64748b',
            'temperature' => $r['temperature'], 'type' => $r['type'], 'type_label' => LEAD_FOLLOWUP_TYPES[$r['type']] ?? $r['type'],
            'due_at' => $r['due_at'], 'priority' => $r['priority'], 'status' => $r['status'], 'remark' => $r['remark'],
            'outcome' => $r['outcome'], 'outcome_label' => $r['outcome'] ? (LEAD_CALL_OUTCOMES[$r['outcome']]['label'] ?? $r['outcome']) : null,
            'assigned_to' => $r['assigned_to'] ? (int)$r['assigned_to'] : null, 'assigned_name' => leadUserName($pdo, $r['assigned_to'] ? (int)$r['assigned_to'] : null),
            'done_at' => $r['done_at'], 'done_by_name' => leadUserName($pdo, $r['done_by'] ? (int)$r['done_by'] : null),
            'is_overdue' => $r['status'] === 'pending' && strtotime($r['due_at']) < time(),
        ];
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'scope' => $scope, 'counts' => $counts];
}

/** Pending follow-up counts for the header bell / dashboard: "mine" always, "all" for admin/manager. */
function leadCounts(PDO $pdo): array {
    $now = date('Y-m-d H:i:s'); $ts = date('Y-m-d 00:00:00'); $te = date('Y-m-d 23:59:59'); $wk = date('Y-m-d 23:59:59', strtotime('+7 days'));
    $sql = "SELECT COALESCE(SUM(fu.due_at < ?), 0) AS overdue, COALESCE(SUM(fu.due_at >= ? AND fu.due_at <= ?), 0) AS today,
                   COALESCE(SUM(fu.due_at > ? AND fu.due_at <= ?), 0) AS next_7_days
            FROM lead_followups fu JOIN leads l ON l.id = fu.lead_id
            WHERE fu.status = 'pending' AND l.is_spam = 0 AND l.stage NOT IN ('won','lost')";
    $p = [$now, $now, $te, $te, $wk]; // "today" = still due later today (overdue ones are counted once, as overdue)
    $st = $pdo->prepare($sql . " AND fu.assigned_to = ?");
    $st->execute(array_merge($p, [leadUserId()]));
    $out = ['mine' => array_map('intval', $st->fetch(PDO::FETCH_ASSOC))];
    $st = $pdo->prepare("SELECT COUNT(*) FROM leads WHERE is_spam = 0 AND stage = 'new' AND assigned_to = ?");
    $st->execute([leadUserId()]);
    $out['mine']['new_leads'] = (int)$st->fetchColumn();
    if (leadSeeAll()) {
        $st = $pdo->prepare($sql);
        $st->execute($p);
        $out['all'] = array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
        $out['all']['unassigned'] = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE is_spam = 0 AND assigned_to IS NULL AND stage NOT IN ('won','lost')")->fetchColumn();
        $out['all']['new_today'] = (int)$pdo->query("SELECT COUNT(*) FROM leads WHERE is_spam = 0 AND created_at >= CURDATE()")->fetchColumn();
    }
    return $out;
}

/** Kanban board: every stage with its total and up to 100 leads (won/lost: latest 20). Filters: q, source, assigned_to, temperature. */
function leadBoard(PDO $pdo, array $f): array {
    $keep = array_intersect_key($f, array_flip(['q', 'source', 'assigned_to', 'temperature']));
    $columns = [];
    foreach (array_keys(LEAD_STAGES) as $stage) {
        $closed = in_array($stage, ['won', 'lost'], true);
        $res = leadList($pdo, ['stage' => $stage, 'sort' => $closed ? 'updated' : 'score', 'per_page' => $closed ? 20 : 100] + $keep);
        $columns[] = ['key' => $stage, 'label' => LEAD_STAGES[$stage]['label'], 'color' => LEAD_STAGES[$stage]['color'], 'total' => $res['total'], 'rows' => $res['rows']];
    }
    return ['columns' => $columns];
}
