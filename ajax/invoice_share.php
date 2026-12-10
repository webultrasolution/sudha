<?php
/**
 * Invoice sharing API (JSON): email with the invoice PDF, WhatsApp log, history.
 * GET = read, POST = write (CSRF header X-CSRF-Token, added by header.php's fetch/xhr wrapper; pages without header.php
 * must send csrf_token themselves). Logic: includes/invoice_share_functions.php.
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/invoice_share_functions.php';

$action = $_REQUEST['action'] ?? '';

function invShareOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

try {
    invShareEnsureSchema($pdo);
    if (in_array($action, ['send_email', 'log_whatsapp'], true)) {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') invShareOut(['success' => false, 'message' => 'Use POST.'], 405);
        if (!CsrfToken::validate()) invShareOut(['success' => false, 'message' => 'Page expired. Refresh and try again.', 'error' => 'csrf_token_invalid'], 403);
    }
    $id = (int)($_REQUEST['invoice_id'] ?? 0);

    switch ($action) {
        case 'info':
            invShareOut(['success' => true] + invShareInfo($pdo, $id));
        case 'last_sent':
            if (!invShareCan()) throw new InvoiceShareError('You do not have access to invoices.');
            $ids = $_GET['ids'] ?? '';
            invShareOut(['success' => true, 'last_sent' => invShareLastSent($pdo, is_array($ids) ? $ids : explode(',', (string)$ids))]);
        case 'send_email':
            @set_time_limit(120);
            $r = invShareSendEmail($pdo, $id, $_POST);
            $msg = 'Sent to ' . implode(', ', $r['sent']) . ($r['failed'] ? '. Could not send to ' . implode(', ', $r['failed']) . '.' : '.');
            invShareOut(['success' => true, 'message' => $msg] + $r + ['history' => invShareHistory($pdo, $id)]);
        case 'log_whatsapp':
            $r = invShareLogWhatsApp($pdo, $id, (string)($_POST['phone'] ?? ''));
            invShareOut(['success' => true] + $r + ['history' => invShareHistory($pdo, $id)]);
    }
    invShareOut(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (InvoiceShareError $e) {
    invShareOut(['success' => false, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('invoice_share.php: ' . $e->getMessage());
    invShareOut(['success' => false, 'message' => 'Something went wrong. Please try again.'], 500);
}
