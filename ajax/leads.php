<?php
/**
 * Lead management API (JSON). GET = read, POST = write (CSRF header X-CSRF-Token, added by header.php's fetch/xhr wrapper).
 * Contract: docs/LEAD_MANAGEMENT_PLAN.md and the Antigravity prompt. Logic lives in includes/lead_functions.php.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/lead_functions.php';

$action = $_REQUEST['action'] ?? '';

function leadsOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}
function leadsIds(): array {
    $ids = $_POST['ids'] ?? ($_POST['id'] ?? []);
    if (!is_array($ids)) $ids = explode(',', (string)$ids);
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) throw new LeadError('Select at least one lead.');
    return $ids;
}

try {
    leadEnsureSchema($pdo);
    if (!leadCan('view')) leadsOut(['success' => false, 'message' => 'You do not have access to leads.'], 403);

    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $writes = ['save', 'stage', 'assign', 'log_call', 'log_contact', 'followup_add', 'followup_done', 'followup_cancel', 'spam', 'delete', 'convert'];
    if (in_array($action, $writes, true)) {
        if (!$isPost) leadsOut(['success' => false, 'message' => 'Use POST.'], 405);
        if (!CsrfToken::validate()) leadsOut(['success' => false, 'message' => 'Page expired. Refresh and try again.', 'error' => 'csrf_token_invalid'], 403);
        if ($action === 'delete') { /* checked in leadDelete */ }
        elseif ($action === 'save' && empty($_POST['id'])) { if (!leadCan('add')) throw new LeadError('You do not have permission to add leads.'); }
        elseif (!leadCan('edit')) throw new LeadError('You do not have permission to edit leads.');
    }

    switch ($action) {
        case 'meta':
            leadsOut(['success' => true] + leadMeta($pdo));

        case 'list':
            leadImportWebsiteEnquiries($pdo);
            leadSyncLinks($pdo);
            leadsOut(['success' => true] + leadList($pdo, $_GET));

        case 'board':
            leadImportWebsiteEnquiries($pdo);
            leadSyncLinks($pdo);
            leadsOut(['success' => true] + leadBoard($pdo, $_GET));

        case 'followups':
            leadSyncLinks($pdo);
            leadsOut(['success' => true] + leadFollowupList($pdo, $_GET));

        case 'counts':
            leadSyncLinks($pdo);
            leadsOut(['success' => true] + leadCounts($pdo));

        case 'client_search':
            // for "link an existing client" in the convert modal
            $q = trim((string)($_GET['q'] ?? ''));
            if (mb_strlen($q) < 2) leadsOut(['success' => true, 'clients' => []]);
            $st = $pdo->prepare("SELECT id, name, city, phone, gstin FROM partners WHERE type = 'client' AND status = 'active' AND (name LIKE ? OR phone LIKE ? OR gstin LIKE ?) ORDER BY name LIMIT 15");
            $st->execute(["%$q%", "%$q%", "%$q%"]);
            leadsOut(['success' => true, 'clients' => $st->fetchAll(PDO::FETCH_ASSOC)]);

        case 'export':
            $res = leadList($pdo, ['all_rows' => 1] + $_GET);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="leads_' . date('Ymd_His') . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Lead ID', 'Name', 'Company', 'Phone', 'Email', 'City', 'Source', 'Stage', 'Temperature', 'Score', 'Assigned To', 'Next Follow-up', 'Last Contacted', 'Budget', 'Requirement', 'Created']);
            foreach ($res['rows'] as $r) {
                // leading = + - @ would run as formulas in Excel
                $safe = fn($v) => (is_string($v) && preg_match('/^[=+\-@]/', $v)) ? "'" . $v : $v;
                fputcsv($out, array_map($safe, [$r['lead_code'], $r['name'], $r['company'], $r['phone'], $r['email'], $r['city'], $r['source_label'], $r['stage_label'],
                    $r['temperature_label'], $r['score'], $r['assigned_name'], $r['next_followup_at'], $r['last_contacted_at'], $r['budget'], $r['requirement'], $r['created_at']]));
            }
            fclose($out);
            exit;

        case 'get':
            leadsOut(['success' => true] + leadDetail($pdo, (int)($_GET['id'] ?? 0)));

        case 'check_duplicate':
            $d = leadFindDuplicates($pdo, $_GET['phone'] ?? null, $_GET['email'] ?? null, (int)($_GET['id'] ?? 0));
            leadsOut(['success' => true, 'duplicates' => $d['leads'], 'client_match' => $d['client']]);

        case 'save':
            $r = leadSave($pdo, $_POST);
            if (!empty($r['duplicate'])) leadsOut(['success' => false] + $r);
            leadsOut(['success' => true] + $r);

        case 'stage':
            leadChangeStage($pdo, (int)($_POST['id'] ?? 0), (string)($_POST['stage'] ?? ''), trim((string)($_POST['remark'] ?? '')) ?: null, $_POST['lost_reason'] ?? null);
            leadsOut(['success' => true, 'lead' => leadDecorate($pdo, leadFetch($pdo, (int)$_POST['id']))]);

        case 'assign':
            $uid = ($_POST['user_id'] ?? '') === '' ? null : (int)$_POST['user_id'];
            leadsOut(['success' => true, 'updated' => leadAssign($pdo, leadsIds(), $uid)]);

        case 'log_call':
            $id = (int)($_POST['id'] ?? 0);
            $r = leadLogCall($pdo, $id, (string)($_POST['outcome'] ?? ''), trim((string)($_POST['remark'] ?? '')) ?: null,
                             isset($_POST['duration_sec']) ? (int)$_POST['duration_sec'] : null, $_POST['next_followup_at'] ?? null);
            leadsOut(['success' => true, 'lead' => leadDecorate($pdo, leadFetch($pdo, $id))] + $r);

        case 'log_contact':
            leadLogContact($pdo, (int)($_POST['id'] ?? 0), (string)($_POST['channel'] ?? ''), trim((string)($_POST['remark'] ?? '')) ?: null);
            leadsOut(['success' => true]);

        case 'followup_add':
            $fid = leadAddFollowup($pdo, (int)($_POST['lead_id'] ?? 0), $_POST);
            leadsOut(['success' => true, 'followup_id' => $fid]);

        case 'followup_done':
            $next = leadCloseFollowup($pdo, (int)($_POST['followup_id'] ?? 0), 'done', $_POST['outcome'] ?? null,
                                      trim((string)($_POST['remark'] ?? '')) ?: null, leadCleanDateTime($_POST['next_due_at'] ?? null), $_POST['next_type'] ?? null);
            leadsOut(['success' => true, 'next_followup_id' => $next]);

        case 'followup_cancel':
            leadCloseFollowup($pdo, (int)($_POST['followup_id'] ?? 0), 'cancelled', null, trim((string)($_POST['remark'] ?? '')) ?: null);
            leadsOut(['success' => true]);

        case 'spam':
            leadsOut(['success' => true, 'updated' => leadSetSpam($pdo, leadsIds(), !empty($_POST['is_spam']))]);

        case 'delete':
            leadsOut(['success' => true, 'deleted' => leadDelete($pdo, leadsIds())]);

        case 'convert':
            $r = leadConvertToClient($pdo, (int)($_POST['id'] ?? 0), $_POST);
            if (!empty($r['duplicate'])) leadsOut(['success' => false] + $r);
            leadsOut(['success' => true] + $r);
    }
    leadsOut(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (LeadError $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    leadsOut(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('ajax/leads.php ' . $action . ': ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    leadsOut(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
