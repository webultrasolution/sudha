<?php
/**
 * GST reconciliation API (JSON; CSV for export). Logic: includes/gst_recon_functions.php.
 * View needs Financials view; upload / delete need admin or Financials edit. POST needs the CSRF token
 * (header.php's fetch wrapper adds X-CSRF-Token; for a FormData upload it is added too).
 *  GET  action=meta                       -> companies [{id, name, gstin}], imports [...], default from/to (FY in header)
 *  GET  action=report&from=&to=&entity_id= -> bills, not_in_books, summary, vendors, months
 *  GET  action=export&from=&to=&entity_id= -> CSV of the bills + 2B documents not in books
 *  POST action=import (file=2B .json/.xlsx, our_gstin?, return_period? MMYYYY) -> import result
 *  POST action=delete_import (id)          -> admin only
 */
include_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/ajax_auth.php';
include_once __DIR__ . '/../includes/functions.php';
include_once __DIR__ . '/../includes/csrf.php';
include_once __DIR__ . '/../includes/fy_functions.php';
require_once __DIR__ . '/../includes/gst_recon_functions.php';

$out = function (array $d, int $code = 200) { http_response_code($code); header('Content-Type: application/json'); echo json_encode($d); exit; };
$isAdmin = ($_SESSION['user_role'] ?? '') === 'admin';
if (!$isAdmin && !canView('financials')) $out(['success' => false, 'message' => 'You do not have access to GST reconciliation.'], 403);
$canEdit = $isAdmin || canEdit('financials');
$validDate = fn($d) => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
$action = $_REQUEST['action'] ?? '';

try {
    gstEnsureSchema($pdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !CsrfToken::validate()) $out(['success' => false, 'message' => 'Page expired. Refresh and try again.'], 403);

    switch ($action) {
        case 'meta':
            $fy = fyRange();
            $out(['success' => true, 'companies' => array_values(array_map(fn($e) => ['id' => (int)$e['id'], 'name' => $e['name'], 'gstin' => strtoupper($e['gstin'])], gstEntities($pdo))),
                  'imports' => gstImports($pdo), 'from' => $fy['from'], 'to' => $fy['to'], 'fy_label' => $fy['label'], 'can_edit' => $canEdit, 'is_admin' => $isAdmin]);

        case 'report':
        case 'export':
            $from = $validDate($_GET['from'] ?? null); $to = $validDate($_GET['to'] ?? null);
            $eid = intval($_GET['entity_id'] ?? 0) ?: null;
            $rec = gstReconcile($pdo, $from, $to, $eid);
            if ($action === 'report') $out(['success' => true] + $rec + ['vendors' => gstVendorSummary($rec)]);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="gst_reconciliation_' . ($from ?: 'all') . '_' . ($to ?: 'all') . '.csv"');
            $o = fopen('php://output', 'w');
            fwrite($o, "\xEF\xBB\xBF");
            $label = ['matched' => 'Filed (matched)', 'value_mismatch' => 'Filed, value differs', 'probable' => 'Probably filed (check number)', 'not_filed' => 'NOT FILED by vendor', 'no_gstin' => 'Vendor GSTIN missing', 'no_gst' => 'No GST charged', 'no_2b' => 'GSTR-2B for this month not uploaded'];
            fputcsv($o, ['Status', 'PO No', 'Vendor', 'Vendor GSTIN', 'Bill No', 'Bill Date', 'Bill Value', 'GST in bill', '2B Doc No', '2B Date', '2B Value', '2B GST', '2B Month', 'Vendor filed on', 'ITC available', 'Value difference']);
            foreach ($rec['bills'] as $b) {
                $m = $b['match'] ?? [];
                fputcsv($o, [$label[$b['status']] ?? $b['status'], $b['po_number'], $b['vendor_name'], $b['vendor_gstin'], $b['vendor_invoice_no'], $b['bill_date'], $b['bill_value'], $b['gst'],
                    $m['doc_no'] ?? '', $m['doc_date'] ?? '', $m['doc_value'] ?? '', $m['gst'] ?? '', $m['return_period'] ?? '', $m['supplier_filed_on'] ?? '', $m['itc_available'] ?? '', $m['value_diff'] ?? '']);
            }
            fputcsv($o, []);
            fputcsv($o, ['In GSTR-2B but not in our books']);
            fputcsv($o, ['Our GSTIN', 'Supplier GSTIN', 'Supplier', 'Doc No', 'Doc Date', 'Value', 'GST', '2B Month', 'ITC available']);
            foreach ($rec['not_in_books'] as $l) fputcsv($o, [$l['our_gstin'], $l['supplier_gstin'], $l['supplier_name'], $l['doc_no'], $l['doc_date'], $l['doc_value'], $l['gst'], $l['return_period'], $l['itc_available']]);
            exit;

        case 'import':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['success' => false, 'message' => 'Use POST.'], 405);
            if (!$canEdit) $out(['success' => false, 'message' => 'Only admin or accounts can upload GSTR-2B.'], 403);
            $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) $out(['success' => false, 'message' => 'Choose the GSTR-2B file (.json or .xlsx).'], 422);
            if (!preg_match('/\.(json|xlsx|zip)$/i', $f['name'])) $out(['success' => false, 'message' => 'Upload the .json or .xlsx GSTR-2B file from the GST portal.'], 422);
            $path = $f['tmp_name'];
            // The portal gives the JSON inside a .zip: take the first .json out of it
            if (preg_match('/\.zip$/i', $f['name'])) {
                $zip = new ZipArchive();
                if ($zip->open($path) !== true) throw new Exception('Could not open the zip file.');
                $json = null;
                for ($i = 0; $i < $zip->numFiles; $i++) { $n = $zip->getNameIndex($i); if (preg_match('/\.json$/i', $n)) { $json = $zip->getFromIndex($i); break; } }
                $zip->close();
                if ($json === null) throw new Exception('No JSON file inside this zip.');
                $path = tempnam(sys_get_temp_dir(), 'g2b');
                file_put_contents($path, $json);
            }
            $period = preg_replace('/\D/', '', (string)($_POST['return_period'] ?? ''));
            $r = gstImport2B($pdo, $path, basename($f['name']), ['our_gstin' => $_POST['our_gstin'] ?? '', 'return_period' => $period], (int)($_SESSION['user_id'] ?? 0) ?: null);
            if ($path !== $f['tmp_name']) @unlink($path);
            $out(['success' => true, 'message' => "GSTR-2B {$r['return_period']} of {$r['company']} imported: {$r['lines']} documents."] + $r + ['imports' => gstImports($pdo)]);

        case 'delete_import':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$isAdmin) $out(['success' => false, 'message' => 'Only admin can remove an upload.'], 403);
            gstDeleteImport($pdo, intval($_POST['id'] ?? 0));
            $out(['success' => true, 'message' => 'Upload removed.', 'imports' => gstImports($pdo)]);
    }
    $out(['success' => false, 'message' => 'Unknown action.'], 400);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()], 422);
}
