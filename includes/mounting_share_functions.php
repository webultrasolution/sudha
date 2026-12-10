<?php
/**
 * Send a Flex Mounting payment to the labour contractor: what work it pays for (each entry's date, sites, sq.ft,
 * rate, labour, food, travel, misc, description, total), what was paid now and what is still due, plus the payment
 * voucher (the attachment uploaded with the payment).
 *  - Email (SMTP): automatic when the payment is approved and the contractor has an email; can be re-sent.
 *  - WhatsApp: the page opens WhatsApp with the contractor's number and this message (the user presses Send);
 *    the voucher is linked in the message and offered for download / paste.
 * Every send is recorded in mounting_share_log. Used by ajax/mounting_trip_api.php.
 */
require_once __DIR__ . '/mounting_functions.php';

function mountShareEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    if (!$pdo->query("SHOW COLUMNS FROM mounting_contractors LIKE 'email'")->fetch()) {
        $pdo->exec("ALTER TABLE mounting_contractors ADD COLUMN email VARCHAR(150) NULL AFTER mobile");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS mounting_share_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        payment_number VARCHAR(50) NOT NULL,
        channel ENUM('email','whatsapp') NOT NULL,
        recipient VARCHAR(200) NOT NULL,
        status ENUM('sent','failed','opened') NOT NULL COMMENT 'opened = WhatsApp opened with the message',
        auto TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = sent automatically on approval',
        error VARCHAR(255) NULL,
        sent_by INT NULL,
        sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_payment (payment_number, sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function mountShareWaNumber(?string $mobile): ?string {
    $d = preg_replace('/\D/', '', (string)$mobile);
    if (strlen($d) === 12 && substr($d, 0, 2) === '91') $d = substr($d, 2);
    if (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('/^[6-9]\d{9}$/', $d) ? '91' . $d : null;
}

function mountShareNum($v): string {
    $s = number_format((float)$v, 2, '.', '');
    return rtrim(rtrim($s, '0'), '.');
}

/**
 * The payment (all rows of one payment number) with the work it pays for. Only approved, not reverted payments
 * can be sent. $key = payment number (or "#<row id>" for old payments without a number).
 */
function mountSharePayment(PDO $pdo, string $key): array {
    $key = trim($key);
    if ($key === '') throw new Exception('Payment not found.');
    if ($key[0] === '#') { $where = 'p.id = ?'; $par = [(int)substr($key, 1)]; }
    else { $where = 'p.payment_number = ?'; $par = [$key]; }
    $st = $pdo->prepare("SELECT p.*, t.trip_number, t.trip_date, t.mounting_date, t.brand_campaign, t.rate_per_sqft, t.total_sqft,
                                t.labour_amount, t.food_amount, t.travel_amount, t.misc_amount, t.total_amount AS trip_total, t.description,
                                t.paid_amount AS trip_paid, t.contractor_id, t.entity_id AS trip_entity
                         FROM mounting_payments p JOIN mounting_trips t ON t.id = p.trip_id
                         WHERE $where AND p.kind = 'payment' ORDER BY t.trip_date, t.id");
    $st->execute($par);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) throw new Exception('Payment not found.');
    $active = array_values(array_filter($rows, fn($r) => $r['status'] === 'active' && $r['approval_status'] !== 'rejected'));
    if (!$active) throw new Exception('This payment was reverted or rejected, so there is nothing to send.');
    if ($active[0]['approval_status'] !== 'approved') throw new Exception('This payment is waiting for admin approval. It can be sent once it is approved.');

    $first = $active[0];
    $contractor = ['id' => $first['contractor_id'] ? (int)$first['contractor_id'] : null, 'name' => $first['contractor_name'], 'mobile' => $first['contractor_mobile'], 'email' => null];
    if ($contractor['id']) {
        $c = $pdo->prepare("SELECT name, mobile, email FROM mounting_contractors WHERE id = ?");
        $c->execute([$contractor['id']]);
        if ($row = $c->fetch(PDO::FETCH_ASSOC)) {
            $contractor['name'] = $row['name'] ?: $contractor['name'];
            $contractor['mobile'] = $row['mobile'] ?: $contractor['mobile'];
            $contractor['email'] = $row['email'] ?: null;
        }
    }
    $contractor['whatsapp_number'] = mountShareWaNumber($contractor['mobile']);

    $siteSt = $pdo->prepare("SELECT s.site_code, s.name, s.location, ts.sqft FROM mounting_trip_sites ts LEFT JOIN sites s ON s.id = ts.site_id WHERE ts.trip_id = ? ORDER BY ts.id");
    $entries = [];
    $tot = ['sqft' => 0.0, 'labour' => 0.0, 'food' => 0.0, 'travel' => 0.0, 'misc' => 0.0, 'total' => 0.0, 'paid_now' => 0.0, 'balance' => 0.0];
    foreach ($active as $r) {
        $siteSt->execute([$r['trip_id']]);
        $sites = array_map(fn($s) => ['code' => $s['site_code'], 'name' => $s['name'], 'location' => $s['location'], 'sqft' => (float)$s['sqft']], $siteSt->fetchAll(PDO::FETCH_ASSOC));
        $balance = round((float)$r['trip_total'] - (float)$r['trip_paid'], 2);
        $entries[] = [
            'trip_number' => $r['trip_number'], 'trip_date' => $r['trip_date'], 'mounting_date' => $r['mounting_date'] ?: $r['trip_date'],
            'brand_campaign' => $r['brand_campaign'], 'sites' => $sites,
            'sqft' => (float)$r['total_sqft'], 'rate' => (float)$r['rate_per_sqft'], 'labour' => (float)$r['labour_amount'],
            'food' => (float)$r['food_amount'], 'travel' => (float)$r['travel_amount'], 'misc' => (float)$r['misc_amount'],
            'total' => (float)$r['trip_total'], 'description' => $r['description'],
            'paid_now' => (float)$r['amount'], 'balance' => max(0, $balance),
        ];
        foreach (['sqft' => 'total_sqft', 'labour' => 'labour_amount', 'food' => 'food_amount', 'travel' => 'travel_amount', 'misc' => 'misc_amount', 'total' => 'trip_total', 'paid_now' => 'amount'] as $k => $col) {
            $tot[$k] = round($tot[$k] + (float)$r[$col], 2);
        }
        $tot['balance'] = round($tot['balance'] + max(0, $balance), 2);
    }
    $att = $first['attachment'] ?: null;
    $attPath = $att ? MOUNTING_UPLOAD_DIR . basename($att) : null;
    return [
        'payment' => [
            'payment_number' => $first['payment_number'] ?: ('#' . $first['id']), 'paid_date' => $first['paid_date'],
            'payment_mode' => $first['payment_mode'], 'payment_ref' => $first['payment_ref'], 'notes' => $first['notes'],
            'amount' => $tot['paid_now'], 'entity_id' => $first['entity_id'] ?: $first['trip_entity'],
            'attachment' => ($attPath && is_file($attPath)) ? basename($att) : null,
            'attachment_url' => ($attPath && is_file($attPath)) ? BASE_URL . 'uploads/mounting_payments/' . rawurlencode(basename($att)) : null,
        ],
        'contractor' => $contractor, 'entries' => $entries, 'totals' => $tot,
    ];
}

/** WhatsApp text (plain, *bold*) describing the work and the payment. */
function mountShareWhatsAppText(array $d): string {
    $p = $d['payment']; $t = $d['totals'];
    $company = trim((string)(resolveCompanyDetails($p['entity_id'])['name'] ?? '')) ?: 'Sudha Creative';
    $L = [];
    $L[] = 'Namaste ' . $d['contractor']['name'] . ',';
    $L[] = "Your payment of *Rs. " . number_format($t['paid_now'], 2) . "* has been made on " . date('d-m-Y', strtotime($p['paid_date']))
         . ' (' . $p['payment_mode'] . ($p['payment_ref'] ? ', Ref: ' . $p['payment_ref'] : '') . '). Payment No: ' . $p['payment_number'] . '.';
    $L[] = '';
    $L[] = '*Work details*';
    foreach ($d['entries'] as $i => $e) {
        $sites = implode(', ', array_map(fn($s) => trim(($s['code'] ?: '') . ($s['name'] && $s['name'] !== $s['code'] ? ' ' . $s['name'] : '')), $e['sites']));
        $L[] = ($i + 1) . '. ' . date('d-m-Y', strtotime($e['mounting_date'])) . ' | ' . $e['trip_number'] . ($e['brand_campaign'] ? ' | ' . $e['brand_campaign'] : '');
        if ($sites !== '') $L[] = '   Sites: ' . $sites;
        $L[] = '   ' . mountShareNum($e['sqft']) . ' sq.ft x Rs. ' . mountShareNum($e['rate']) . ' = Rs. ' . number_format($e['labour'], 2);
        $extra = [];
        if ($e['food'] > 0) $extra[] = 'Food Rs. ' . number_format($e['food'], 2);
        if ($e['travel'] > 0) $extra[] = 'Travel Rs. ' . number_format($e['travel'], 2);
        if ($e['misc'] > 0) $extra[] = 'Misc Rs. ' . number_format($e['misc'], 2);
        if ($extra) $L[] = '   ' . implode(', ', $extra);
        if (trim((string)$e['description']) !== '') $L[] = '   Note: ' . preg_replace('/\s+/', ' ', trim($e['description']));
        $L[] = '   Total Rs. ' . number_format($e['total'], 2) . ' | Paid now Rs. ' . number_format($e['paid_now'], 2) . ($e['balance'] > 0.009 ? ' | Due Rs. ' . number_format($e['balance'], 2) : '');
    }
    $L[] = '';
    $L[] = '*Total: ' . mountShareNum($t['sqft']) . ' sq.ft, work Rs. ' . number_format($t['total'], 2) . '*'
         . ' (labour ' . number_format($t['labour'], 2) . ($t['food'] > 0 ? ', food ' . number_format($t['food'], 2) : '')
         . ($t['travel'] > 0 ? ', travel ' . number_format($t['travel'], 2) : '') . ($t['misc'] > 0 ? ', misc ' . number_format($t['misc'], 2) : '') . ')';
    $L[] = '*Paid now: Rs. ' . number_format($t['paid_now'], 2) . '*' . ($t['balance'] > 0.009 ? ' | Still due: Rs. ' . number_format($t['balance'], 2) : ' | Fully paid');
    if ($p['attachment_url']) $L[] = 'Payment voucher: ' . $p['attachment_url'];
    $L[] = '';
    $L[] = 'Regards,';
    $L[] = 'Accounts, ' . $company;
    return implode("\n", $L);
}

/** Email subject and HTML body (table of entries). */
function mountShareEmail(array $d): array {
    $p = $d['payment']; $t = $d['totals'];
    $co = resolveCompanyDetails($p['entity_id']);
    $company = trim((string)($co['name'] ?? '')) ?: 'Sudha Creative';
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $rs = fn($v) => 'Rs. ' . number_format((float)$v, 2);
    $rowsHtml = '';
    foreach ($d['entries'] as $e) {
        $sites = implode(', ', array_map(fn($s) => trim(($s['code'] ?: '') . ($s['name'] && $s['name'] !== $s['code'] ? ' ' . $s['name'] : '')), $e['sites']));
        $rowsHtml .= '<tr>'
            . '<td>' . $h(date('d-m-Y', strtotime($e['mounting_date']))) . '<br><small>' . $h($e['trip_number']) . '</small></td>'
            . '<td>' . $h($e['brand_campaign'] ?: '-') . '<br><small>' . $h($sites ?: '-') . '</small>'
            . (trim((string)$e['description']) !== '' ? '<br><small><i>' . $h($e['description']) . '</i></small>' : '') . '</td>'
            . '<td style="text-align:right">' . $h(mountShareNum($e['sqft'])) . '</td>'
            . '<td style="text-align:right">' . $h(mountShareNum($e['rate'])) . '</td>'
            . '<td style="text-align:right">' . $h(number_format($e['labour'], 2)) . '</td>'
            . '<td style="text-align:right">' . $h(number_format($e['food'], 2)) . '</td>'
            . '<td style="text-align:right">' . $h(number_format($e['travel'], 2)) . '</td>'
            . '<td style="text-align:right">' . $h(number_format($e['misc'], 2)) . '</td>'
            . '<td style="text-align:right"><b>' . $h(number_format($e['total'], 2)) . '</b></td>'
            . '<td style="text-align:right">' . $h(number_format($e['paid_now'], 2)) . '</td>'
            . '<td style="text-align:right">' . $h(number_format($e['balance'], 2)) . '</td></tr>';
    }
    $th = 'style="background:#f1f5f9;text-align:left;padding:6px;border:1px solid #e2e8f0;font-size:12px"';
    $body = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1e293b;line-height:1.5">'
        . '<p>Namaste ' . $h($d['contractor']['name']) . ',</p>'
        . '<p>Your payment of <b>' . $h($rs($t['paid_now'])) . '</b> has been made on <b>' . $h(date('d-m-Y', strtotime($p['paid_date']))) . '</b> by '
        . $h($p['payment_mode']) . ($p['payment_ref'] ? ' (Ref: ' . $h($p['payment_ref']) . ')' : '') . '. Payment No: <b>' . $h($p['payment_number']) . '</b>.'
        . ($p['notes'] ? '<br>Note: ' . $h($p['notes']) : '') . '</p>'
        . '<p>Details of the work this payment covers:</p>'
        . '<table cellspacing="0" cellpadding="6" style="border-collapse:collapse;font-size:12px;width:100%">'
        . "<tr><th $th>Date / Entry</th><th $th>Brand / Sites</th><th $th>Sq.ft</th><th $th>Rate</th><th $th>Labour</th><th $th>Food</th><th $th>Travel</th><th $th>Misc</th><th $th>Total</th><th $th>Paid now</th><th $th>Due</th></tr>"
        . str_replace('<td', '<td style="border:1px solid #e2e8f0;padding:6px;vertical-align:top"', $rowsHtml)
        . '<tr style="font-weight:bold;background:#f8fafc"><td colspan="2" style="border:1px solid #e2e8f0;padding:6px">Total</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(mountShareNum($t['sqft'])) . '</td><td style="border:1px solid #e2e8f0"></td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['labour'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['food'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['travel'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['misc'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['total'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['paid_now'], 2)) . '</td>'
        . '<td style="border:1px solid #e2e8f0;padding:6px;text-align:right">' . $h(number_format($t['balance'], 2)) . '</td></tr></table>'
        . '<p>' . ($t['balance'] > 0.009 ? 'Still due on these entries: <b>' . $h($rs($t['balance'])) . '</b>.' : 'These entries are fully paid.')
        . ($p['attachment'] ? ' The payment voucher is attached.' : '') . '</p>'
        . '<p>Regards,<br>Accounts Department<br>' . $h($company) . '</p></div>';
    return ['subject' => 'Payment ' . $p['payment_number'] . ' of Rs. ' . number_format($t['paid_now'], 2) . ' - ' . $company, 'body' => $body];
}

function mountShareLog(PDO $pdo, string $number, string $channel, string $recipient, string $status, bool $auto = false, ?string $error = null): void {
    $pdo->prepare("INSERT INTO mounting_share_log (payment_number, channel, recipient, status, auto, error, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
        ->execute([$number, $channel, mb_substr($recipient, 0, 200), $status, $auto ? 1 : 0, $error ? mb_substr($error, 0, 255) : null, (int)($_SESSION['user_id'] ?? 0) ?: null]);
}

function mountShareHistory(PDO $pdo, string $number): array {
    $st = $pdo->prepare("SELECT l.channel, l.recipient, l.status, l.auto, l.error, l.sent_at, u.name AS sent_by_name
                         FROM mounting_share_log l LEFT JOIN users u ON u.id = l.sent_by WHERE l.payment_number = ? ORDER BY l.id DESC LIMIT 20");
    $st->execute([$number]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Everything the "Send to contractor" dialog needs. */
function mountShareInfo(PDO $pdo, string $key): array {
    $d = mountSharePayment($pdo, $key);
    $mail = mountShareEmail($d);
    return $d + ['whatsapp_text' => mountShareWhatsAppText($d), 'email_subject' => $mail['subject'], 'history' => mountShareHistory($pdo, $d['payment']['payment_number'])];
}

/**
 * Email the payment details (+ voucher attached). $to: address(es); empty = the contractor's saved email.
 * Returns ['sent' => [...], 'failed' => [...]]. Throws when nothing could be sent.
 */
function mountShareSendEmail(PDO $pdo, string $key, ?string $to = null, bool $auto = false, ?callable $mailer = null): array {
    $d = mountSharePayment($pdo, $key);
    $number = $d['payment']['payment_number'];
    $list = [];
    foreach (preg_split('/[\s,;]+/', (string)($to !== null && trim($to) !== '' ? $to : $d['contractor']['email'])) as $e) {
        $e = strtolower(trim($e));
        if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $list[$e] = $e;
    }
    if (!$list) throw new Exception($to !== null && trim($to) !== '' ? 'Enter a valid email address.' : 'No email address for this contractor. Add it in Contractors or type one.');
    if (count($list) > 5) throw new Exception('Send to at most 5 email addresses at a time.');
    $mail = mountShareEmail($d);
    $attachments = [];
    if ($d['payment']['attachment']) {
        $path = MOUNTING_UPLOAD_DIR . $d['payment']['attachment'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'][$ext] ?? 'application/octet-stream';
        if (filesize($path) <= 10 * 1024 * 1024) {
            $attachments[] = ['name' => 'Payment_Voucher_' . preg_replace('/[^A-Za-z0-9_\-]+/', '_', $number) . '.' . $ext, 'content' => base64_encode(file_get_contents($path)), 'type' => $mime];
        }
    }
    $mailer = $mailer ?: 'sendSystemEmail';
    $sent = []; $failed = [];
    foreach ($list as $addr) {
        $ok = false;
        try { $ok = (bool)$mailer($addr, $mail['subject'], $mail['body'], $attachments); } catch (Throwable $e) { error_log('mounting share email: ' . $e->getMessage()); }
        mountShareLog($pdo, $number, 'email', $addr, $ok ? 'sent' : 'failed', $auto, $ok ? null : 'SMTP send failed');
        if ($ok) $sent[] = $addr; else $failed[] = $addr;
    }
    if (!$sent) throw new Exception('The email could not be sent (mail server refused it). Please try again later.');
    if (function_exists('logActivity')) logActivity('mounting_payment_email', 'mounting_payments', null, "Payment $number details emailed to " . implode(', ', $sent) . ($auto ? ' (auto)' : ''));
    return ['sent' => $sent, 'failed' => $failed];
}

/**
 * Called right after a payment is saved as approved, or approved by admin: emails the contractor when an email is
 * saved. Never throws (the payment itself must not fail because of mail). Returns what to tell the user and
 * the data the page needs to offer WhatsApp.
 */
function mountShareAfterApproval(PDO $pdo, string $key, ?callable $mailer = null): array {
    try {
        mountShareEnsureSchema($pdo);
        $d = mountSharePayment($pdo, $key);
        $out = ['payment_number' => $d['payment']['payment_number'], 'contractor' => $d['contractor']['name'],
                'whatsapp_number' => $d['contractor']['whatsapp_number'], 'email' => $d['contractor']['email'], 'email_sent' => false, 'email_error' => null];
        if ($d['contractor']['email']) {
            try { mountShareSendEmail($pdo, $key, null, true, $mailer); $out['email_sent'] = true; }
            catch (Throwable $e) { $out['email_error'] = $e->getMessage(); }
        }
        return $out;
    } catch (Throwable $e) {
        error_log('mountShareAfterApproval: ' . $e->getMessage());
        return ['payment_number' => $key, 'email_sent' => false, 'email_error' => null];
    }
}

function mountShareLogWhatsApp(PDO $pdo, string $key, string $phone): array {
    $d = mountSharePayment($pdo, $key);
    $num = mountShareWaNumber($phone);
    if (!$num) throw new Exception('Enter a valid 10-digit WhatsApp number.');
    mountShareLog($pdo, $d['payment']['payment_number'], 'whatsapp', $num, 'opened');
    return ['whatsapp_number' => $num, 'history' => mountShareHistory($pdo, $d['payment']['payment_number'])];
}
