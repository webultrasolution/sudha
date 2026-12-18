<?php
/**
 * Client Outstanding Statement (payment reminder): only bills with a balance, client-friendly columns.
 * The full ledger exports (export_ledger_pdf.php / export_ledger_csv.php) are untouched.
 *   ?partner_id=ID [&format=excel]
 */
include_once __DIR__ . '/../../config/db.php';
include_once __DIR__ . '/../../includes/functions.php';
include_once __DIR__ . '/../../includes/outstanding_functions.php';
include_once __DIR__ . '/../../includes/fy_functions.php';

checkAuth();
requirePermission('financials', 'view');

$partnerId = intval($_GET['partner_id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM partners WHERE id = ? AND type IN ('client', 'vendor')");
$stmt->execute([$partnerId]);
$client = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$client) { http_response_code(404); die('Partner not found.'); }
$isVendor = $client['type'] === 'vendor';
// Placeholder values typed into partner records ("NA", "-", "nil") should not print on the statement
foreach (['contact_person', 'phone', 'email', 'gstin', 'address', 'billing_address'] as $k) {
    if (in_array(strtolower(trim((string)($client[$k] ?? ''))), ['na', 'n/a', 'n.a.', '-', '--', 'nil', 'none', 'null', '0'], true)) $client[$k] = '';
}
// Wording differs: clients owe us (receivables), we owe vendors (payables)
$L = $isVendor
    ? ['title' => 'STATEMENT OF PAYABLES', 'file' => 'Payables_Statement', 'received' => 'Paid', 'balance' => 'Balance Payable',
       'total' => 'Total Payable', 'less' => 'Less: payments made to vendor not adjusted against the bills above', 'net' => 'Net Amount Payable',
       'empty' => 'No pending bills. All vendor bills are settled', 'to' => 'Vendor']
    : ['title' => 'STATEMENT OF OUTSTANDING', 'file' => 'Outstanding_Statement', 'received' => 'Received', 'balance' => 'Balance Due',
       'total' => 'Total Outstanding', 'less' => 'Less: payments received not adjusted against the bills above', 'net' => 'Net Amount Payable',
       'empty' => 'No outstanding bills. All bills are settled', 'to' => 'To'];

$activeEntityId = $_SESSION['active_entity_id'] ?? null;
$company = resolveCompanyDetails($activeEntityId);

// No credit period: overdue days are counted from the bill date (client's choice)
$asOf = date('Y-m-d');
$st = getOutstandingStatement($pdo, $partnerId, $client['type'], $activeEntityId, 0, $asOf);
$oldestDays = $st['bills'] ? max(array_column($st['bills'], 'overdue_days')) : 0;
// Bills from before the FY chosen in the header are dues brought forward (b/f) from an earlier year
$osFy = fyRange();
$isBf = fn($b) => substr((string)$b['bill_date'], 0, 10) < $osFy['from'];
$bfBills = array_values(array_filter($st['bills'], $isBf));
$bfDue = round(array_sum(array_column($bfBills, 'balance')), 2);
// Balance column only when some bill is part-paid; otherwise it would repeat Total Amount
$showBal = (bool)array_filter($st['bills'], fn($b) => $b['received'] > 0);
$span = $showBal ? 9 : 8;   // label colspan in the deduction / net rows (12 or 11 total cols)
// One line per payment behind the "Less" amount: what it was, mode, reference, note
$creditText = function ($c) use ($isVendor) {
    $label = $c['type'] === 'excess'
        ? 'Excess ' . ($isVendor ? 'paid' : 'received') . ' on bill ' . $c['bill_no'] . ' (' . formatCurrency($c['bill_paid']) . ' against bill of ' . formatCurrency($c['bill_total']) . ')'
        : ($c['type'] === 'other_bill'
            ? ($isVendor ? 'Paid' : 'Received') . ' against ' . $c['bill_no'] . ' (bill not in this statement)'
            : 'On account / advance');
    $parts = [$label];
    foreach ([$c['mode'], $c['ref'] !== '' ? 'Ref: ' . $c['ref'] : '', $c['note']] as $x) {
        if ($x !== '' && stripos(implode(' ', $parts), $x) === false) $parts[] = $x;
    }
    return implode(' · ', $parts);
};
$dmy = fn($d) => $d ? date('d-M-Y', strtotime($d)) : '';
// Booking / PO period of a bill ("01-Nov-2025 to 31-Jan-2026"); printing bills have none
// An invoice with several services (rent + mounting...) gives one line per service with its own dates
$periodLines = fn($b) => servicePeriodLines(!empty($b['booking_id'])
    ? bookingServicePeriods($pdo, $b['booking_id'], $b['period_from'], $b['period_to'])
    : [['service' => '', 'start' => $b['period_from'] ?? '', 'end' => $b['period_to'] ?? '']], 'd-M-Y', ' to ');
$sumCol = fn($k) => round(array_sum(array_column($st['bills'], $k)), 2);
// Lines shown under the bill number, one fact per line: type, PO, client PO + date, campaign, brand
$billInfo = function ($b) use ($isVendor, $dmy) {
    $campaign = trim((string)$b['campaign_name']);
    $brand = trim((string)$b['brand_name']);
    $poDate = !empty($b['customer_po_date']) && $b['customer_po_date'] !== '0000-00-00' ? $dmy($b['customer_po_date']) : '';
    return array_values(array_filter([
        $b['kind'],
        $isVendor && !empty($b['ref_no']) && $b['ref_no'] !== $b['bill_no'] ? 'PO: ' . $b['ref_no'] : '',
        !empty($b['customer_po_no']) ? 'Client PO: ' . trim($b['customer_po_no']) : '',
        $poDate !== '' ? 'Client PO Date: ' . $poDate : '',
        $campaign !== '' ? 'Campaign: ' . $campaign : '',
        $brand !== '' && strcasecmp($brand, $campaign) !== 0 ? 'Brand: ' . $brand : '',
    ]));
};
$fileBase = $L['file'] . '_' . preg_replace('/[^A-Za-z0-9]+/', '_', trim($client['name'])) . '_' . date('d-m-Y');

// ---------------------------------------------------------------------------------------------
// Excel (SpreadsheetML, same approach as the existing ledger Excel export)
// ---------------------------------------------------------------------------------------------
if (($_GET['format'] ?? '') === 'excel') {
    $x = fn($v) => str_replace("\n", '&#10;', htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
    $cell = fn($v, $style = 'Txt', $type = 'String') => '<Cell ss:StyleID="' . $style . '"><Data ss:Type="' . $type . '">' . $x($v) . '</Data></Cell>';
    $num = fn($v, $style = 'Num') => '<Cell ss:StyleID="' . $style . '"><Data ss:Type="Number">' . round((float)$v, 2) . '</Data></Cell>';
    header('Content-Type: application/vnd.ms-excel; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fileBase . '.xls"');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">';
    echo '<Styles>
        <Style ss:ID="Txt"><Font ss:FontName="Calibri" ss:Size="10"/></Style>
        <Style ss:ID="Wrap"><Font ss:FontName="Calibri" ss:Size="10"/><Alignment ss:WrapText="1"/></Style>
        <Style ss:ID="Title"><Font ss:FontName="Calibri" ss:Size="14" ss:Bold="1"/></Style>
        <Style ss:ID="Bold"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1"/></Style>
        <Style ss:ID="Head"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#0F766E" ss:Pattern="Solid"/><Alignment ss:WrapText="1"/></Style>
        <Style ss:ID="Num"><Font ss:FontName="Calibri" ss:Size="10"/><NumberFormat ss:Format="#,##0.00"/></Style>
        <Style ss:ID="NumBold"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1"/><NumberFormat ss:Format="#,##0.00"/><Interior ss:Color="#FEE2E2" ss:Pattern="Solid"/></Style>
        <Style ss:ID="Red"><Font ss:FontName="Calibri" ss:Size="10" ss:Bold="1" ss:Color="#B91C1C"/></Style>
    </Styles>';
    echo '<Worksheet ss:Name="Outstanding"><Table>';
    foreach ([6, 20, 16, 14, 24, 16, 24, 36, 15, 13, 15, ...($showBal ? [16] : []), 13] as $w) echo '<Column ss:Width="' . ($w * 6) . '"/>';
    echo '<Row>' . $cell($company['name'], 'Title') . '</Row>';
    echo '<Row>' . $cell(ucwords(strtolower($L['title'])) . ' as on ' . $dmy($asOf), 'Bold') . '</Row>';
    echo '<Row>' . $cell(($isVendor ? 'Vendor: ' : 'Client: ') . trim($client['name']), 'Bold') . '</Row>';
    echo '<Row>' . $cell('Overdue days are counted from the bill date' . ($bfBills ? '. (b/f) = brought forward from before ' . $dmy($osFy['from']) . ': ' . formatCurrency($bfDue) : '')) . '</Row><Row/>';
    echo '<Row>' . implode('', array_map(fn($h) => $cell($h, 'Head'), [
        '#', 'Bill / Invoice No.', 'Type', 'Bill Date', 'Client PO', 'Client PO Date', 'Campaign', 'Period', 'Base Amount', 'GST', 'Total Amount', ...($showBal ? [$L['balance']] : []), 'Overdue Days'
    ])) . '</Row>';
    foreach ($st['bills'] as $i => $b) {
        $poDate = !empty($b['customer_po_date']) && $b['customer_po_date'] !== '0000-00-00' ? $dmy($b['customer_po_date']) : '';
        $clientPo = trim((string)($b['customer_po_no'] ?? ''));
        if (empty($clientPo) && $isVendor && !empty($b['ref_no'])) {
            $clientPo = trim((string)$b['ref_no']);
        }
        $camp = trim((string)($b['campaign_name'] ?? ''));
        echo '<Row>' . $cell($i + 1) . $cell($b['bill_no']) . $cell($b['kind']) . $cell($dmy($b['bill_date']) . ($isBf($b) ? ' (b/f)' : ''))
           . $cell($clientPo ?: '—') . $cell($poDate ?: '—') . $cell($camp ?: '—') . $cell(implode("\n", $periodLines($b)), 'Wrap')
           . $num($b['base']) . $num($b['gst']) . $num($b['total']) . ($showBal ? $num($b['balance']) : '')
           . $cell($b['overdue_days'] . ' days', 'Red') . '</Row>';
    }
    $blank = str_repeat($cell(''), 6);
    echo '<Row>' . $cell('') . $cell($L['total'], 'Bold') . $blank . $num($sumCol('base')) . $num($sumCol('gst')) . ($showBal ? $num($sumCol('total')) : '') . $num($st['total_due'], 'NumBold') . '</Row>';
    if ($st['credits'] > 0) {
        $blank = str_repeat($cell(''), $span);
        echo '<Row>' . $cell('') . $cell($L['less']) . $blank . $num(-$st['credits']) . '</Row>';
        foreach ($st['credit_items'] as $c) {
            echo '<Row>' . $cell('') . $cell('   ' . $creditText($c)) . str_repeat($cell(''), 2) . $cell($dmy($c['date'])) . str_repeat($cell(''), $span - 4) . $num(-$c['amount']) . '</Row>';
        }
        echo '<Row>' . $cell('') . $cell('Net Amount Payable', 'Bold') . $blank . $num($st['net_outstanding'], 'NumBold') . '</Row>';
    }
    if (!$isVendor && !empty($company['bank_details'])) {
        echo '<Row/><Row>' . $cell('Bank details:', 'Bold') . '</Row>';
        foreach (preg_split('/\r?\n|\s\|\s/', $company['bank_details']) as $line) if (trim($line) !== '') echo '<Row>' . $cell(trim($line)) . '</Row>';
    }
    echo '</Table></Worksheet></Workbook>';
    logActivity('export', 'outstanding_statement', $partnerId, 'Outstanding statement (Excel) for ' . trim($client['name']));
    exit;
}

// UPI ID inside the company's bank details (e.g. "UPI: sudha@icici") → payment QR
$upiId = preg_match('/\b([a-zA-Z0-9._-]{2,}@[a-zA-Z]{2,})\b/', (string)$company['bank_details'], $m) && stripos($m[1], '.com') === false ? $m[1] : '';
$bankLines = array_values(array_filter(array_map('trim', preg_split('/\r?\n|\s\|\s/', (string)$company['bank_details']))));
$logoPath = !empty($company['letterhead']) ? $company['letterhead'] : ($company['logo'] ?? '');
logActivity('view', 'outstanding_statement', $partnerId, 'Outstanding statement for ' . trim($client['name']));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $isVendor ? 'Payables Statement' : 'Outstanding Statement'; ?> — <?php echo htmlspecialchars(trim($client['name'])); ?></title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
    * { box-sizing: border-box; }
    body { margin: 0; background: #e2e8f0; font-family: 'Inter', Arial, sans-serif; color: #0f172a; }
    .toolbar { position: sticky; top: 0; z-index: 10; background: #0f172a; color: #fff; padding: 10px 16px; display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .toolbar a, .toolbar button { font: inherit; font-size: 13px; font-weight: 700; border: none; border-radius: 8px; padding: 8px 14px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
    .t-light { background: #1e293b; color: #e2e8f0; } .t-red { background: #dc2626; color: #fff; } .t-green { background: #059669; color: #fff; } .t-white { background: #fff; color: #0f172a; }
    .t-wa { background: #25D366; color: #fff; } .t-mail { background: #ea4335; color: #fff; }
    .sw-f { text-align: left; font-size: 13px; } .sw-f label { display: block; font-weight: 700; color: #334155; margin: 10px 0 4px; font-size: 12px; }
    .sw-f input, .sw-f textarea { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1.5px solid #cbd5e1; border-radius: 6px; font: inherit; font-size: 13px; }
    .toolbar form { display: inline-flex; gap: 6px; align-items: center; margin-left: auto; font-size: 13px; }
    .toolbar input { width: 64px; padding: 7px; border-radius: 6px; border: none; font: inherit; }
    .sheet { background: #fff; width: 297mm; max-width: 98vw; min-height: 210mm; margin: 18px auto; padding: 12mm 14mm; box-shadow: 0 10px 30px rgba(0,0,0,0.12); }
    .head { display: flex; justify-content: space-between; gap: 20px; border-bottom: 3px solid #0f766e; padding-bottom: 12px; }
    .co-name { font-size: 18px; font-weight: 800; }
    .co-meta { font-size: 10.5px; color: #475569; line-height: 1.5; margin-top: 4px; }
    .logo { max-height: 60px; max-width: 220px; object-fit: contain; }
    .doc-title { text-align: right; }
    .doc-title h1 { margin: 0; font-size: 17px; letter-spacing: 1px; color: #0f766e; }
    .doc-title div { font-size: 11px; color: #475569; margin-top: 4px; }
    .to { display: flex; justify-content: space-between; gap: 20px; margin: 14px 0; font-size: 11px; }
    .to .k { font-size: 9.5px; font-weight: 800; color: #94a3b8; text-transform: uppercase; letter-spacing: .5px; }
    .to .name { font-size: 13.5px; font-weight: 800; margin: 2px 0; }
    .boxes { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin: 12px 0 14px; }
    .box { border-radius: 8px; padding: 10px 12px; border: 1px solid #e2e8f0; }
    .box .k { font-size: 9.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .4px; }
    .box .v { font-size: 17px; font-weight: 800; margin-top: 3px; }
    table { width: 100%; border-collapse: collapse; font-size: 9.5px; }
    th { background: #0f766e; color: #fff; text-align: left; padding: 6px 4px; font-size: 8.5px; text-transform: uppercase; letter-spacing: .2px; }
    td { padding: 6px 4px; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
    .r { text-align: right; white-space: nowrap; } .nw { white-space: nowrap; }
    .sub { font-size: 9px; color: #64748b; margin-top: 2px; }
    .billno { min-width: 105px; }
    #statement th, #statement td { padding-left: 4px; padding-right: 4px; }
    #statement tr.tot td { font-size: 10px; }
    td .sub { overflow-wrap: anywhere; }
    .info { margin-top: 3px; line-height: 1.45; } .info .sub { margin-top: 0; } .info b { color: #334155; font-weight: 700; }
    th.r { white-space: normal; }
    .od { color: #b91c1c; font-weight: 800; } .nd { color: #047857; font-weight: 700; }
    tr.tot td { font-weight: 800; background: #fef2f2; border-top: 2px solid #0f172a; font-size: 11.5px; }
    tr.less td { color: #475569; } tr.less td { border-bottom: none; }
    tr.cr td { color: #475569; font-size: 9px; padding-top: 3px; padding-bottom: 3px; background: #f8fafc; } tr.net td { font-weight: 800; font-size: 12.5px; background: #0f172a; color: #fff; }
    .pay { display: flex; gap: 16px; margin-top: 18px; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 12px; font-size: 11px; line-height: 1.6; }
    .pay .k { font-size: 9.5px; font-weight: 800; color: #0f766e; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 4px; }
    #qr { width: 110px; height: 110px; }
    .note { font-size: 10px; color: #64748b; margin-top: 14px; line-height: 1.6; }
    .empty { text-align: center; padding: 40px 10px; color: #047857; font-weight: 700; font-size: 14px; }
    @media print { body { background: #fff; } .toolbar { display: none; } .sheet { margin: 0; box-shadow: none; width: auto; min-height: 0; padding: 0; } @page { size: A4 landscape; margin: 8mm; } }
    @media (max-width: 900px) { .sheet { width: auto; margin: 0; padding: 16px; min-height: 0; } .boxes { grid-template-columns: 1fr; } .head, .to { flex-direction: column; } .doc-title { text-align: left; } }
</style>
</head>
<body>
<div class="toolbar">
    <a class="t-light" href="partner_ledger.php?partner_id=<?php echo (int)$partnerId; ?>"><i class="fas fa-arrow-left"></i> Ledger</a>
    <button class="t-wa" onclick="shareWhatsApp()"><i class="fab fa-whatsapp"></i> WhatsApp</button>
    <button class="t-mail" onclick="shareEmail()"><i class="fas fa-paper-plane"></i> Email (SMTP)</button>
    <button class="t-red" onclick="downloadPdf()"><i class="fas fa-file-pdf"></i> Download PDF</button>
    <a class="t-green" href="?partner_id=<?php echo (int)$partnerId; ?>&format=excel"><i class="fas fa-file-excel"></i> Excel</a>
    <button class="t-white" onclick="window.print()"><i class="fas fa-print"></i> Print</button>
</div>

<div class="sheet" id="statement">
    <div class="head">
        <div>
            <?php if ($logoPath): ?><img class="logo" src="../../assets/images/<?php echo htmlspecialchars($logoPath); ?>" alt="<?php echo htmlspecialchars($company['name']); ?>"><?php endif; ?>
            <div class="co-name"><?php echo htmlspecialchars($company['name']); ?></div>
            <div class="co-meta">
                <?php echo nl2br(htmlspecialchars($company['address'])); ?>
                <?php if (!empty($company['phone']) || !empty($company['email'])): ?><br><?php echo htmlspecialchars(trim(($company['phone'] ? 'Ph: ' . $company['phone'] : '') . ($company['email'] ? '  ·  ' . $company['email'] : ''), ' ·')); ?><?php endif; ?>
                <?php if (!empty($company['gstin'])): ?><br>GSTIN: <?php echo htmlspecialchars($company['gstin']); ?><?php endif; ?>
            </div>
        </div>
        <div class="doc-title">
            <h1><?php echo $L['title']; ?></h1>
            <div>As on <strong><?php echo $dmy($asOf); ?></strong></div>
            <div>Overdue days counted from bill date</div>
        </div>
    </div>

    <div class="to">
        <div>
            <div class="k"><?php echo $L['to']; ?></div>
            <div class="name"><?php echo htmlspecialchars(trim($client['name'])); ?></div>
            <?php $addr = trim($client['billing_address'] ?: $client['address'] ?: ''); if ($addr !== ''): ?><div><?php echo nl2br(htmlspecialchars($addr)); ?></div><?php endif; ?>
            <?php if (!empty($client['gstin'])): ?><div>GSTIN: <?php echo htmlspecialchars($client['gstin']); ?></div><?php endif; ?>
        </div>
        <div style="text-align:right;">
            <?php if (!empty($client['contact_person'])): ?><div class="k">Attention</div><div><?php echo htmlspecialchars($client['contact_person']); ?></div><?php endif; ?>
            <?php if (!empty($client['phone'])): ?><div><?php echo htmlspecialchars($client['phone']); ?></div><?php endif; ?>
            <?php if (!empty($client['email'])): ?><div><?php echo htmlspecialchars($client['email']); ?></div><?php endif; ?>
        </div>
    </div>

    <?php if (!$st['bills']): ?>
        <div class="empty"><i class="fas fa-check-circle"></i> <?php echo $L['empty']; ?> as on <?php echo $dmy($asOf); ?>.</div>
    <?php else: ?>
    <div class="boxes">
        <div class="box" style="background:#fef2f2; border-color:#fecaca;"><div class="k" style="color:#b91c1c;">Total Balance Due</div><div class="v" style="color:#b91c1c;"><?php echo formatCurrency($st['total_due']); ?></div></div>
        <div class="box" style="background:#fff7ed; border-color:#fed7aa;"><div class="k" style="color:#c2410c;">Pending Bills</div><div class="v" style="color:#c2410c;"><?php echo count($st['bills']); ?></div></div>
        <div class="box" style="background:#f8fafc;"><div class="k" style="color:#475569;">Oldest Bill</div><div class="v" style="color:#0f172a;"><?php echo (int)$oldestDays; ?> days</div></div>
        <?php if ($bfBills): ?>
        <div class="box" style="background:#eef2ff; border-color:#c7d2fe;"><div class="k" style="color:#3730a3;">Brought Forward (before <?php echo $dmy($osFy['from']); ?>)</div><div class="v" style="color:#3730a3;"><?php echo formatCurrency($bfDue); ?> <span style="font-size:0.6em;">(<?php echo count($bfBills); ?> bill<?php echo count($bfBills) == 1 ? '' : 's'; ?>)</span></div></div>
        <?php endif; ?>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 24px;">#</th>
                <th class="billno">Bill / Invoice No.</th>
                <th style="width: 80px;">Bill Date</th>
                <th style="min-width: 120px;">Client PO</th>
                <th style="width: 85px;">Client PO Date</th>
                <th style="min-width: 110px;">Campaign</th>
                <th style="min-width: 115px;">Period</th>
                <th class="r" style="width: 82px;">Base Amount</th>
                <th class="r" style="width: 72px;">GST</th>
                <th class="r" style="width: 88px;">Total Amount</th>
                <?php if ($showBal): ?><th class="r" style="width: 92px;"><?php echo $L['balance']; ?> (₹)</th><?php endif; ?>
                <th class="r" style="width: 80px;">Overdue Days</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($st['bills'] as $i => $b):
            $poDate = !empty($b['customer_po_date']) && $b['customer_po_date'] !== '0000-00-00' ? $dmy($b['customer_po_date']) : '';
            $clientPo = trim((string)($b['customer_po_no'] ?? ''));
            if (empty($clientPo) && $isVendor && !empty($b['ref_no'])) {
                $clientPo = trim((string)$b['ref_no']);
            }
            $camp = trim((string)($b['campaign_name'] ?? ''));
            $brand = trim((string)($b['brand_name'] ?? ''));
        ?>
            <tr>
                <td><?php echo $i + 1; ?></td>
                <td>
                    <strong><?php echo htmlspecialchars($b['bill_no']); ?></strong>
                    <div class="sub"><?php echo htmlspecialchars($b['kind']); ?></div>
                    <?php if ($isVendor && !empty($b['ref_no']) && $b['ref_no'] !== $b['bill_no'] && $b['ref_no'] !== $clientPo): ?>
                        <div class="sub">PO: <?php echo htmlspecialchars($b['ref_no']); ?></div>
                    <?php endif; ?>
                </td>
                <td class="nw"><?php echo $dmy($b['bill_date']); ?><?php if ($isBf($b)): ?><div class="sub" style="color:#4338ca; font-weight:700;">b/f</div><?php endif; ?></td>
                <td><strong><?php echo htmlspecialchars($clientPo ?: '—'); ?></strong></td>
                <td class="nw"><?php echo $poDate ?: '—'; ?></td>
                <td>
                    <strong><?php echo htmlspecialchars($camp ?: '—'); ?></strong>
                    <?php if (!empty($brand) && strcasecmp($brand, $camp) !== 0): ?>
                        <div class="sub" style="font-size: 8.5px; color: #64748b;">Brand: <?php echo htmlspecialchars($brand); ?></div>
                    <?php endif; ?>
                </td>
                <td class="nw"><?php echo implode('<br>', array_map(fn($l) => str_replace([': ', ' to '], [':<br>', '<div class="sub">to ', ], htmlspecialchars($l)) . (strpos($l, ' to ') !== false ? '</div>' : ''), $periodLines($b))) ?: '—'; ?></td>
                <td class="r"><?php echo formatCurrency($b['base']); ?></td>
                <td class="r"><?php echo formatCurrency($b['gst']); ?></td>
                <?php if ($showBal): ?>
                <td class="r"><?php echo formatCurrency($b['total']); ?></td>
                <td class="r"><strong><?php echo formatCurrency($b['balance']); ?></strong></td>
                <?php else: ?>
                <td class="r"><strong><?php echo formatCurrency($b['total']); ?></strong></td>
                <?php endif; ?>
                <td class="r"><span class="od"><?php echo (int)$b['overdue_days']; ?> days</span></td>
            </tr>
        <?php endforeach; ?>
            <tr class="tot">
                <td></td>
                <td colspan="6"><?php echo $L['total']; ?> (<?php echo count($st['bills']); ?> bill<?php echo count($st['bills']) == 1 ? '' : 's'; ?>)</td>
                <td class="r"><?php echo formatCurrency($sumCol('base')); ?></td>
                <td class="r"><?php echo formatCurrency($sumCol('gst')); ?></td>
                <?php if ($showBal): ?><td class="r"><?php echo formatCurrency($sumCol('total')); ?></td><?php endif; ?>
                <td class="r"><?php echo formatCurrency($st['total_due']); ?></td>
                <td></td>
            </tr>
            <?php if ($st['credits'] > 0): ?>
            <tr class="less"><td></td><td colspan="<?php echo $span; ?>"><strong><?php echo $L['less']; ?></strong></td><td class="r"><strong>− <?php echo formatCurrency($st['credits']); ?></strong></td><td></td></tr>
            <?php foreach ($st['credit_items'] as $c): ?>
            <tr class="cr"><td></td><td><?php echo htmlspecialchars($creditText($c)); ?></td><td class="nw"><?php echo $dmy($c['date']) ?: '—'; ?></td><td colspan="<?php echo $span - 2; ?>"></td><td class="r">− <?php echo formatCurrency($c['amount']); ?></td><td></td></tr>
            <?php endforeach; ?>
            <tr class="net"><td></td><td colspan="<?php echo $span; ?>">Net Amount Payable</td><td class="r"><?php echo formatCurrency(max(0, $st['net_outstanding'])); ?></td><td></td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    <?php endif; ?>

    <?php if (!$isVendor && ($bankLines || $upiId)): ?>
    <div class="pay">
        <div style="flex:1;">
            <div class="k">Payment Details</div>
            <div><strong><?php echo htmlspecialchars($company['name']); ?></strong></div>
            <?php foreach ($bankLines as $line): ?><div><?php echo htmlspecialchars($line); ?></div><?php endforeach; ?>
            <?php if ($upiId): ?><div>UPI: <strong><?php echo htmlspecialchars($upiId); ?></strong></div><?php endif; ?>
        </div>
        <?php if ($upiId && $st['net_outstanding'] > 0): ?>
        <div style="text-align:center;"><div id="qr"></div><div class="sub">Scan to pay <?php echo formatCurrency($st['net_outstanding']); ?></div></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="note">
        <?php if ($isVendor): ?>
        Bills pending payment as per our books. Please check against your records and let us know of any difference.
        <?php else: ?>
        Please arrange payment of the balance due at the earliest. If you have already paid, kindly share the payment reference so we can update our records.
        <?php endif; ?>
        Bills settled in full are not listed. This is a computer-generated statement and does not require a signature.
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<?php if (!$isVendor && $upiId && $st['net_outstanding'] > 0): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
new QRCode(document.getElementById('qr'), {
    text: <?php echo json_encode('upi://pay?pa=' . $upiId . '&pn=' . rawurlencode($company['name']) . '&am=' . number_format($st['net_outstanding'], 2, '.', '') . '&cu=INR&tn=' . rawurlencode('Outstanding ' . trim($client['name']))); ?>,
    width: 110, height: 110, correctLevel: QRCode.CorrectLevel.M
});
</script>
<?php endif; ?>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="../../assets/js/wa_share.js?v=20261023"></script>
<?php
// Summary used by the WhatsApp / email share text
$shareCo = trim($company['name']);
$shareLines = [
    'Pending bills: ' . count($st['bills']),
    ($isVendor ? 'Total payable: ' : 'Total balance due: ') . formatCurrency($st['total_due']),
    'Oldest bill: ' . (int)$oldestDays . ' days',
];
if ($st['credits'] > 0) $shareLines[] = 'Net amount payable: ' . formatCurrency(max(0, $st['net_outstanding']));
$shareAsk = $isVendor
    ? 'These bills are pending payment as per our books. Please check against your records and let us know of any difference.'
    : 'Kindly arrange payment of the balance due at the earliest. If you have already paid, please share the payment reference so we can update our records.';
$share = [
    'partnerId' => (int)$partnerId,
    'name'      => trim($client['name']),
    'phone'     => (string)($client['phone'] ?? ''),
    'email'     => (string)($client['email'] ?? ''),
    'file'      => $fileBase . '.pdf',
    'subject'   => ($isVendor ? 'Statement of Payables' : 'Outstanding Statement') . ': ' . trim($client['name']) . ' - ' . $shareCo,
    'mailText'  => 'Dear ' . trim($client['name']) . ",\n\nPlease find attached the " . strtolower($isVendor ? 'Statement of Payables' : 'Outstanding Statement') . ' as on ' . $dmy($asOf) . ".\n\n"
                   . implode("\n", $shareLines) . "\n\n" . $shareAsk . "\n\nRegards,\nAccounts - " . $shareCo,
    'billed'    => round(array_sum(array_column($st['bills'], 'total')), 2),
    'received'  => round(array_sum(array_column($st['bills'], 'received')), 2),
    'net'       => round((float)$st['net_outstanding'], 2),
    'netText'   => formatCurrency(max(0, $st['net_outstanding'])),
    'label'     => $isVendor ? 'PAYABLE' : 'DUE',
];
?>
<script>
const SHARE = <?php echo json_encode($share, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

function pdfWorker() {
    return html2pdf().set({
        margin: [8, 8, 8, 8],
        filename: SHARE.file,
        image: { type: 'jpeg', quality: 0.96 },
        html2canvas: { scale: 2, useCORS: true },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' },
        pagebreak: { mode: ['css', 'legacy'], avoid: 'tr' }
    }).from(document.getElementById('statement'));
}
function downloadPdf() { pdfWorker().save(); }
function blobToBase64(blob) {
    return new Promise((resolve, reject) => {
        const r = new FileReader();
        r.onloadend = () => resolve(String(r.result).split(',')[1] || '');
        r.onerror = reject;
        r.readAsDataURL(blob);
    });
}
function busy(title) {
    Swal.fire({ title, allowOutsideClick: false, showConfirmButton: false, didOpen: () => Swal.showLoading() });
}

function shareWhatsApp() {
    waSharePopup({
        title: 'Share Statement via WhatsApp',
        phone: SHARE.phone,
        phoneLabel: SHARE.label === 'PAYABLE' ? 'Vendor WhatsApp Number' : 'Client WhatsApp Number',
        fileLabel: SHARE.file,
        subtitle: SHARE.name + ' • ' + SHARE.netText + ' ' + SHARE.label + ' • Ready for WhatsApp',
        kind: 'pdf',
        getFiles: async () => [new File([await pdfWorker().outputPdf('blob')], SHARE.file, { type: 'application/pdf' })]
    });
}

async function shareEmail() {
    const { value: f } = await Swal.fire({
        title: '<span style="color:#ea4335"><i class="fas fa-paper-plane"></i> Email via SMTP</span>',
        html: `<div class="sw-f">
            <label>To <span style="color:#ef4444">*</span></label>
            <input id="em_to" value="${esc(SHARE.email)}" placeholder="accounts@party.com, owner@party.com">
            <label>Subject</label>
            <input id="em_subject" value="${esc(SHARE.subject)}">
            <label>Message</label>
            <textarea id="em_text" rows="9">${esc(SHARE.mailText)}</textarea>
            <div style="font-size:11.5px;color:#059669;margin-top:8px;"><i class="fas fa-paperclip"></i> ${esc(SHARE.file)} will be attached.</div>
        </div>`,
        width: 560, showCancelButton: true, confirmButtonColor: '#ea4335',
        confirmButtonText: '<i class="fas fa-paper-plane"></i> Send',
        preConfirm: () => {
            const to = document.getElementById('em_to').value.trim();
            if (!to) { Swal.showValidationMessage('Enter at least one email address.'); return false; }
            return { to, subject: document.getElementById('em_subject').value.trim(), text: document.getElementById('em_text').value.trim() };
        }
    });
    if (!f) return;

    busy('Sending to ' + f.to + '...');
    try {
        const blob = await pdfWorker().outputPdf('blob');
        const fd = new FormData();
        fd.append('partner_id', SHARE.partnerId);
        fd.append('statement_kind', 'outstanding');
        fd.append('email', f.to);
        fd.append('subject', f.subject);
        fd.append('message', f.text);
        fd.append('total_billed', SHARE.billed);
        fd.append('total_received', SHARE.received);
        fd.append('outstanding', SHARE.net);
        fd.append('balance_label', SHARE.label);
        fd.append('ledger_pdf_base64', await blobToBase64(blob));
        fd.append('ledger_pdf_name', SHARE.file);
        const raw = await (await fetch('../../ajax/send_ledger_email.php', { method: 'POST', body: fd })).text();
        let res;
        try { res = JSON.parse(raw); } catch (e) { throw new Error(raw.slice(0, 300) || 'Invalid server response.'); }
        Swal.fire(res.success
            ? { icon: 'success', title: 'Email sent', text: res.message, confirmButtonColor: '#0d9488' }
            : { icon: 'error', title: 'Not sent', text: res.message || 'SMTP send failed.' });
    } catch (e) {
        Swal.fire('Error', e.message || 'Network error.', 'error');
    }
}
</script>
</body>
</html>
