<?php
/**
 * Send an invoice to the client: by email (SMTP, invoice PDF attached) or WhatsApp (the page copies/downloads the
 * PDF and opens WhatsApp with the client's number and a ready message). Every send is recorded in invoice_share_log.
 * The PDF is rendered in the browser from the invoice page (same as PO / ledger emails) and posted as base64.
 * API: ajax/invoice_share.php. UI contract: docs/INVOICE_SHARE_ANTIGRAVITY_PROMPT.md.
 */

class InvoiceShareError extends Exception {}

const INVSHARE_MAX_RECIPIENTS = 5;
const INVSHARE_MAX_PDF_BYTES = 8 * 1024 * 1024;

function invShareEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS invoice_share_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_id INT NOT NULL,
        channel ENUM('email','whatsapp') NOT NULL,
        recipient VARCHAR(200) NOT NULL COMMENT 'email address or phone number',
        subject VARCHAR(255) NULL,
        status ENUM('sent','failed','opened') NOT NULL COMMENT 'opened = WhatsApp was opened with the message',
        error VARCHAR(255) NULL,
        sent_by INT NULL,
        sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_invoice (invoice_id, sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function invShareCan(): bool {
    return ($_SESSION['user_role'] ?? '') === 'admin' || canView('invoices');
}

/** 10-digit Indian numbers get 91 in front; anything shorter than 10 digits is not usable. */
function invSharePhone(?string $p): ?string {
    $d = preg_replace('/\D/', '', (string)$p);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    if (strlen($d) === 10) return '91' . $d;
    return strlen($d) >= 11 && strlen($d) <= 15 ? $d : null;
}

/** All valid addresses from a comma/semicolon/space separated string, lower-cased and unique. */
function invShareEmails(?string $s): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', (string)$s) as $e) {
        $e = strtolower(trim($e));
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $out[$e] = $e;
    }
    return array_values($out);
}

/**
 * The invoice with its booking, client and company. Refuses invoices that are pending approval or rejected:
 * those must not reach a client.
 */
function invShareFetch(PDO $pdo, int $invoiceId): array {
    if (!invShareCan()) throw new InvoiceShareError('You do not have access to invoices.');
    $st = $pdo->prepare("SELECT i.*, b.booking_number, b.campaign_name, b.start_date, b.end_date, b.brand_name, b.client_id,
                                p.name AS client_name, p.email AS client_email, p.phone AS client_phone, p.contact_person
                         FROM invoices i
                         JOIN bookings b ON b.id = i.booking_id
                         LEFT JOIN partners p ON p.id = b.client_id
                         WHERE i.id = ?");
    $st->execute([$invoiceId]);
    $inv = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inv) throw new InvoiceShareError('Invoice not found.');
    $status = (string)($inv['approval_status'] ?? '');
    if ($status === 'pending_approval') throw new InvoiceShareError('This invoice is waiting for admin approval. It can be sent once it is approved.');
    if ($status === 'rejected') throw new InvoiceShareError('This invoice was rejected and cannot be sent.');
    $inv['is_quotation'] = !empty($inv['is_quotation']);
    $inv['kind_label'] = $inv['is_quotation'] ? 'Quotation' : ($inv['type'] === 'ro' ? 'RO Invoice' : 'Tax Invoice');
    $inv['invoice_date'] = $inv['invoice_date'] ?: substr((string)$inv['created_at'], 0, 10);
    $inv['company'] = resolveCompanyDetails($inv['entity_id'] ?? null);
    return $inv;
}

function invShareMoney($n): string {
    return '₹' . number_format((float)$n, 2);
}

/** Default subject, message and WhatsApp text, filled from the invoice. */
function invShareDefaults(array $inv): array {
    $company = trim((string)($inv['company']['name'] ?? '')) ?: 'Sudha Creative';
    $no = $inv['invoice_number'] ?: ('#' . $inv['id']);
    $date = date('d-m-Y', strtotime($inv['invoice_date']));
    $kind = $inv['kind_label'];
    $campaign = trim((string)($inv['campaign_name'] ?? ''));
    $period = (!empty($inv['start_date']) && !empty($inv['end_date']))
        ? date('d-m-Y', strtotime($inv['start_date'])) . ' to ' . date('d-m-Y', strtotime($inv['end_date'])) : '';
    $amount = invShareMoney($inv['total_amount']);
    $greet = trim((string)($inv['contact_person'] ?: $inv['client_name'])) ?: 'Sir/Madam';

    $lines = ["Dear $greet,", '', "As per your requirement, please find attached our $kind $no dated $date" . ($campaign !== '' ? " for the campaign \"$campaign\"" : '') . '.', ''];
    $lines[] = "$kind No: $no";
    $lines[] = "Date: $date";
    if ($campaign !== '') $lines[] = "Campaign: $campaign";
    if ($period !== '') $lines[] = "Period: $period";
    $lines[] = "Amount: $amount" . ($inv['is_quotation'] ? '' : ' (incl. GST)');
    $lines[] = '';
    $lines[] = 'Kindly arrange the payment at the earliest. For any query, please reply to this email.';
    $lines[] = '';
    $lines[] = 'Regards,';
    $lines[] = 'Accounts Department';
    $lines[] = $company;

    $wa = "Dear $greet,\nPlease find attached our $kind *$no* dated $date" . ($campaign !== '' ? " for \"$campaign\"" : '') . ".\nAmount: *$amount*\n\nRegards,\nAccounts Department, $company";
    return [
        'subject' => "$kind $no dated $date - $company",
        'message' => implode("\n", $lines),
        'whatsapp_text' => $wa,
        'pdf_name' => preg_replace('/[^A-Za-z0-9_\-]+/', '_', str_replace(' ', '_', $kind) . '_' . $no) . '.pdf',
    ];
}

function invShareHistory(PDO $pdo, int $invoiceId): array {
    $st = $pdo->prepare("SELECT l.channel, l.recipient, l.subject, l.status, l.error, l.sent_at, u.name AS sent_by_name
                         FROM invoice_share_log l LEFT JOIN users u ON u.id = l.sent_by WHERE l.invoice_id = ? ORDER BY l.id DESC LIMIT 20");
    $st->execute([$invoiceId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Everything the share dialog needs. */
function invShareInfo(PDO $pdo, int $invoiceId): array {
    $inv = invShareFetch($pdo, $invoiceId);
    $page = ($inv['type'] === 'ro' ? 'modules/operations/generate_ro_invoice.php' : 'modules/operations/generate_invoice.php') . '?booking_id=' . (int)$inv['booking_id'];
    return [
        'invoice' => [
            'id' => (int)$inv['id'], 'invoice_number' => $inv['invoice_number'], 'kind_label' => $inv['kind_label'], 'is_quotation' => $inv['is_quotation'],
            'invoice_date' => $inv['invoice_date'], 'total_amount' => (float)$inv['total_amount'], 'booking_id' => (int)$inv['booking_id'],
            'booking_number' => $inv['booking_number'], 'campaign_name' => $inv['campaign_name'], 'page_url' => $page,
        ],
        'client' => [
            'id' => $inv['client_id'] ? (int)$inv['client_id'] : null, 'name' => $inv['client_name'], 'contact_person' => $inv['contact_person'],
            'emails' => invShareEmails($inv['client_email']), 'phone' => $inv['client_phone'], 'whatsapp_number' => invSharePhone($inv['client_phone']),
        ],
        'defaults' => invShareDefaults($inv),
        'history' => invShareHistory($pdo, $invoiceId),
    ];
}

function invShareLog(PDO $pdo, int $invoiceId, string $channel, string $recipient, string $status, ?string $subject = null, ?string $error = null): void {
    $pdo->prepare("INSERT INTO invoice_share_log (invoice_id, channel, recipient, subject, status, error, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$invoiceId, $channel, mb_substr($recipient, 0, 200), $subject !== null ? mb_substr($subject, 0, 255) : null, $status,
                   $error !== null ? mb_substr($error, 0, 255) : null, (int)($_SESSION['user_id'] ?? 0) ?: null]);
}

/**
 * Email the invoice. $in: to (comma separated, up to 5), subject, message (plain text; line breaks kept),
 * pdf_base64 (the invoice PDF, required), pdf_name (optional).
 * Returns sent and failed address lists; at least one must succeed or an error is thrown.
 */
function invShareSendEmail(PDO $pdo, int $invoiceId, array $in, ?callable $mailer = null): array {
    $inv = invShareFetch($pdo, $invoiceId);
    $def = invShareDefaults($inv);
    $to = invShareEmails($in['to'] ?? '');
    if (!$to) throw new InvoiceShareError('Enter at least one valid email address.');
    if (count($to) > INVSHARE_MAX_RECIPIENTS) throw new InvoiceShareError('Send to at most ' . INVSHARE_MAX_RECIPIENTS . ' email addresses at a time.');
    $subject = trim(preg_replace('/[\r\n]+/', ' ', (string)($in['subject'] ?? ''))) ?: $def['subject'];
    $message = trim((string)($in['message'] ?? '')) ?: $def['message'];

    $b64 = preg_replace('#^data:application/pdf;base64,#', '', trim((string)($in['pdf_base64'] ?? '')));
    $pdf = $b64 !== '' ? base64_decode($b64, true) : false;
    if ($pdf === false || $pdf === '') throw new InvoiceShareError('The invoice PDF could not be created. Please try again.');
    if (strncmp($pdf, '%PDF', 4) !== 0) throw new InvoiceShareError('The attachment is not a PDF.');
    if (strlen($pdf) > INVSHARE_MAX_PDF_BYTES) throw new InvoiceShareError('The invoice PDF is too large to email (over 8 MB).');
    $pdfName = preg_replace('/[^A-Za-z0-9_\-.]+/', '_', (string)($in['pdf_name'] ?? '')) ?: $def['pdf_name'];
    if (!preg_match('/\.pdf$/i', $pdfName)) $pdfName .= '.pdf';

    $co = $inv['company'];
    $body = "<div style=\"font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1e293b;line-height:1.55;max-width:640px\">"
          . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'))
          . "<hr style=\"border:none;border-top:1px solid #e2e8f0;margin:18px 0 10px\">"
          . "<div style=\"font-size:11px;color:#64748b\">" . htmlspecialchars(trim(($co['name'] ?? '') . (empty($co['address']) ? '' : ' • ' . $co['address'])), ENT_QUOTES, 'UTF-8')
          . (empty($co['phone']) ? '' : '<br>Ph: ' . htmlspecialchars($co['phone'], ENT_QUOTES, 'UTF-8'))
          . (empty($co['email']) ? '' : ' | Email: ' . htmlspecialchars($co['email'], ENT_QUOTES, 'UTF-8'))
          . "</div></div>";
    $attachments = [['name' => $pdfName, 'content' => base64_encode($pdf), 'type' => 'application/pdf']];
    $mailer = $mailer ?: 'sendSystemEmail';

    $sent = []; $failed = [];
    foreach ($to as $addr) {
        $ok = false;
        try { $ok = (bool)$mailer($addr, $subject, $body, $attachments); } catch (Throwable $e) { error_log('invoice email: ' . $e->getMessage()); }
        invShareLog($pdo, $invoiceId, 'email', $addr, $ok ? 'sent' : 'failed', $subject, $ok ? null : 'SMTP send failed');
        if ($ok) $sent[] = $addr; else $failed[] = $addr;
    }
    if (!$sent) throw new InvoiceShareError('The email could not be sent (mail server refused it). Please try again later.');
    if (function_exists('logActivity')) logActivity('invoice_email', 'invoices', $invoiceId, $inv['kind_label'] . ' ' . $inv['invoice_number'] . ' emailed to ' . implode(', ', $sent));
    return ['sent' => $sent, 'failed' => $failed];
}

/** Record that WhatsApp was opened for this invoice (the user still presses Send in WhatsApp). */
function invShareLogWhatsApp(PDO $pdo, int $invoiceId, string $phone): array {
    $inv = invShareFetch($pdo, $invoiceId);
    $num = invSharePhone($phone);
    if (!$num) throw new InvoiceShareError('Enter a valid WhatsApp number (10 digits).');
    invShareLog($pdo, $invoiceId, 'whatsapp', $num, 'opened');
    if (function_exists('logActivity')) logActivity('invoice_whatsapp', 'invoices', $invoiceId, $inv['kind_label'] . ' ' . $inv['invoice_number'] . " shared on WhatsApp to $num");
    return ['whatsapp_number' => $num];
}

/** Last send per invoice, for showing a "Sent" mark in invoice lists. $ids: invoice ids. */
function invShareLastSent(PDO $pdo, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT l.invoice_id, l.channel, l.recipient, l.sent_at FROM invoice_share_log l
                         JOIN (SELECT invoice_id, MAX(id) AS id FROM invoice_share_log WHERE status IN ('sent','opened') AND invoice_id IN ($in) GROUP BY invoice_id) m ON m.id = l.id");
    $st->execute($ids);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['invoice_id']] = ['channel' => $r['channel'], 'recipient' => $r['recipient'], 'sent_at' => $r['sent_at']];
    return $out;
}
