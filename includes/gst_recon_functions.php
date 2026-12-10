<?php
/**
 * GST reconciliation (no API cost): did the vendor file our bill in his GSTR-1?
 * Upload the GSTR-2B downloaded from the GST portal (JSON, or the Excel file) for each month; every vendor bill in the
 * Purchase Register (approved vendor POs with the vendor's invoice no / date / amount) is matched against it by the
 * vendor's GSTIN and the invoice number:
 *   matched        - found in 2B, value agrees (vendor has filed; ITC available)
 *   value_mismatch - found in 2B but the invoice value differs
 *   probable       - same vendor GSTIN, invoice number written differently but same number / same value and date
 *   not_filed      - not in any uploaded 2B: vendor has not filed it yet (or filed it under another GSTIN) -> follow up
 *   no_gstin       - vendor has no GSTIN saved but the bill has GST, cannot be checked
 *   no_gst         - no GST charged on the bill (unregistered vendor / exempt): no ITC involved, nothing to follow up
 *   no_2b          - the GSTR-2B of the bill's month is not uploaded yet for that company: upload it first
 * and 2B lines that match no bill are listed as not_in_books (a bill we have not entered).
 * A vendor filing late shows in a later month's 2B, so bills are matched against every uploaded month.
 * Used by ajax/gst_recon.php.
 */

function gstEnsureSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS gst_2b_imports (
        id INT AUTO_INCREMENT PRIMARY KEY,
        our_gstin VARCHAR(15) NOT NULL,
        entity_id INT NULL,
        return_period CHAR(6) NOT NULL COMMENT 'MMYYYY of the GSTR-2B',
        source ENUM('json','xlsx') NOT NULL,
        file_name VARCHAR(255) NULL,
        line_count INT NOT NULL DEFAULT 0,
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_period (our_gstin, return_period)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gst_2b_lines (
        id INT AUTO_INCREMENT PRIMARY KEY,
        import_id INT NOT NULL,
        doc_type ENUM('B2B','CDNR') NOT NULL DEFAULT 'B2B',
        supplier_gstin VARCHAR(15) NOT NULL,
        supplier_name VARCHAR(255) NULL,
        doc_no VARCHAR(50) NOT NULL,
        doc_no_norm VARCHAR(50) NOT NULL,
        doc_date DATE NULL,
        doc_value DECIMAL(15,2) NOT NULL DEFAULT 0,
        taxable DECIMAL(15,2) NOT NULL DEFAULT 0,
        igst DECIMAL(15,2) NOT NULL DEFAULT 0,
        cgst DECIMAL(15,2) NOT NULL DEFAULT 0,
        sgst DECIMAL(15,2) NOT NULL DEFAULT 0,
        cess DECIMAL(15,2) NOT NULL DEFAULT 0,
        itc_available VARCHAR(10) NULL,
        supplier_period VARCHAR(10) NULL COMMENT 'GSTR-1 period of the supplier',
        supplier_filed_on DATE NULL,
        KEY idx_match (supplier_gstin, doc_no_norm),
        KEY idx_import (import_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Invoice number for matching: letters and digits only, upper case ("INV/0042-26" -> "INV004226"). */
function gstNormNo($no): string {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$no));
}

/** Last group of digits of an invoice number, without leading zeros ("SA/26-27/0042" -> "42"), '' if none. */
function gstNumTail($no): string {
    // drop financial-year parts first ("26-27", "2026-27", "2026-2027"), so "057/SAA/26-27" gives "57"
    $s = preg_replace_callback('/(?<!\d)(20)?(\d{2})[-\/](20)?(\d{2})(?!\d)/', fn($m) => ((int)$m[4] === ((int)$m[2] + 1) % 100) ? ' ' : $m[0], (string)$no);
    return preg_match('/(\d+)\D*$/', $s, $m) ? (ltrim($m[1], '0') ?: '0') : '';
}

function gstValidGstin($g): bool {
    return (bool)preg_match('/^\d{2}[A-Z0-9]{10}[0-9A-Z]Z[0-9A-Z]$/', strtoupper(trim((string)$g)));
}

/** dd-mm-yyyy, dd/mm/yyyy, yyyy-mm-dd or an Excel day number -> Y-m-d (null if not a date). */
function gstDate($v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (is_numeric($v) && $v > 20000 && $v < 80000) return gmdate('Y-m-d', ((int)$v - 25569) * 86400);
    if (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $v, $m)) return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
    $months = ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12];
    if (preg_match('/^(\d{1,2})[-\s]([A-Za-z]{3})[-\s](\d{2,4})$/', $v, $m) && isset($months[strtoupper($m[2])])) {
        $y = strlen($m[3]) === 2 ? 2000 + (int)$m[3] : (int)$m[3];
        return checkdate($months[strtoupper($m[2])], (int)$m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $months[strtoupper($m[2])], $m[1]) : null;
    }
    return null;
}

function gstNum($v): float {
    return round((float)str_replace([',', ' '], '', (string)$v), 2);
}

/**
 * Parse a GSTR-2B file. Returns ['our_gstin' => ?string, 'return_period' => ?'MMYYYY', 'lines' => [...]].
 * JSON: the file from the portal (data.docdata.b2b / cdnr). Excel: the "B2B" (and "B2B-CDNR") sheets.
 */
function gstParse2B(string $path, string $fileName): array {
    $head = (string)file_get_contents($path, false, null, 0, 4);
    if (substr($head, 0, 2) === 'PK') return gstParse2BXlsx($path, $fileName);
    $j = json_decode((string)file_get_contents($path), true);
    if (!is_array($j)) throw new Exception('This is not a GSTR-2B file. Upload the JSON or Excel file downloaded from the GST portal.');
    $d = $j['data'] ?? $j;
    $out = ['our_gstin' => strtoupper($d['gstin'] ?? '') ?: null, 'return_period' => $d['rtnprd'] ?? null, 'lines' => []];
    $docs = $d['docdata'] ?? [];
    foreach ($docs['b2b'] ?? [] as $sup) {
        foreach ($sup['inv'] ?? [] as $inv) {
            $out['lines'][] = ['doc_type' => 'B2B', 'supplier_gstin' => strtoupper($sup['ctin'] ?? ''), 'supplier_name' => $sup['trdnm'] ?? null,
                'doc_no' => (string)($inv['inum'] ?? ''), 'doc_date' => gstDate($inv['dt'] ?? ''), 'doc_value' => gstNum($inv['val'] ?? 0),
                'taxable' => gstNum($inv['txval'] ?? 0), 'igst' => gstNum($inv['igst'] ?? 0), 'cgst' => gstNum($inv['cgst'] ?? 0),
                'sgst' => gstNum($inv['sgst'] ?? 0), 'cess' => gstNum($inv['cess'] ?? 0), 'itc_available' => $inv['itcavl'] ?? null,
                'supplier_period' => $sup['supprd'] ?? null, 'supplier_filed_on' => gstDate($sup['supfildt'] ?? '')];
        }
    }
    foreach ($docs['cdnr'] ?? [] as $sup) {
        foreach ($sup['nt'] ?? [] as $nt) {
            $out['lines'][] = ['doc_type' => 'CDNR', 'supplier_gstin' => strtoupper($sup['ctin'] ?? ''), 'supplier_name' => $sup['trdnm'] ?? null,
                'doc_no' => (string)($nt['ntnum'] ?? ''), 'doc_date' => gstDate($nt['dt'] ?? ''), 'doc_value' => gstNum($nt['val'] ?? 0),
                'taxable' => gstNum($nt['txval'] ?? 0), 'igst' => gstNum($nt['igst'] ?? 0), 'cgst' => gstNum($nt['cgst'] ?? 0),
                'sgst' => gstNum($nt['sgst'] ?? 0), 'cess' => gstNum($nt['cess'] ?? 0), 'itc_available' => $nt['itcavl'] ?? null,
                'supplier_period' => $sup['supprd'] ?? null, 'supplier_filed_on' => gstDate($sup['supfildt'] ?? '')];
        }
    }
    return $out;
}

/** Rows of one sheet of an .xlsx as arrays of strings (column letters -> 0-based index). */
function gstXlsxSheets(string $path): array {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new Exception('Could not open the Excel file.');
    $strings = [];
    if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
        $sx = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        foreach ($sx->si as $si) {
            $t = '';
            if (isset($si->t)) $t = (string)$si->t;
            foreach ($si->r ?? [] as $r) $t .= (string)$r->t;
            $strings[] = $t;
        }
    }
    $wb = simplexml_load_string((string)$zip->getFromName('xl/workbook.xml'), 'SimpleXMLElement', LIBXML_NONET);
    $rels = simplexml_load_string((string)$zip->getFromName('xl/_rels/workbook.xml.rels'), 'SimpleXMLElement', LIBXML_NONET);
    $target = [];
    foreach ($rels->Relationship as $r) $target[(string)$r['Id']] = (string)$r['Target'];
    $sheets = [];
    foreach ($wb->sheets->sheet as $s) {
        $rid = (string)$s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $file = 'xl/' . ltrim(preg_replace('#^/?xl/#', '', $target[$rid] ?? ''), '/');
        $xml = $zip->getFromName($file);
        if ($xml === false) continue;
        $sx = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
        $rows = [];
        foreach ($sx->sheetData->row ?? [] as $row) {
            $vals = [];
            foreach ($row->c as $c) {
                $col = preg_replace('/\d/', '', (string)$c['r']);
                $idx = 0;
                foreach (str_split($col) as $ch) $idx = $idx * 26 + (ord($ch) - 64);
                $v = (string)$c->v;
                if ((string)$c['t'] === 's') $v = $strings[(int)$v] ?? '';
                elseif ((string)$c['t'] === 'inlineStr') $v = (string)$c->is->t;
                $vals[$idx - 1] = trim($v);
            }
            $rows[] = $vals;
        }
        $sheets[(string)$s['name']] = $rows;
    }
    $zip->close();
    return $sheets;
}

function gstParse2BXlsx(string $path, string $fileName): array {
    $sheets = gstXlsxSheets($path);
    $out = ['our_gstin' => null, 'return_period' => null, 'lines' => []];
    // "Read me" sheet: GSTIN and tax period
    foreach ($sheets as $name => $rows) {
        foreach (array_slice($rows, 0, 15) as $r) {
            $line = implode(' ', $r);
            if (!$out['our_gstin'] && preg_match('/\b(\d{2}[A-Z0-9]{10}[0-9A-Z]Z[0-9A-Z])\b/', $line, $m) && stripos($line, 'gstin') !== false) $out['our_gstin'] = $m[1];
            if (!$out['return_period'] && stripos($line, 'period') !== false && preg_match('/\b(January|February|March|April|May|June|July|August|September|October|November|December)\b\D*(\d{4})/i', $line, $m)) {
                $out['return_period'] = sprintf('%02d%04d', date('n', strtotime("1 $m[1] 2000")), $m[2]);
            }
        }
    }
    foreach ($sheets as $name => $rows) {
        $type = preg_match('/^B2B$/i', trim($name)) ? 'B2B' : (preg_match('/^B2B[\s\-]*CDNR$/i', trim($name)) ? 'CDNR' : null);
        if (!$type) continue;
        // Header: the row with "GSTIN of supplier"; the tax columns' names are in that row or the next one
        $h = null;
        foreach ($rows as $i => $r) { if (stripos(implode('|', $r), 'GSTIN of supplier') !== false) { $h = $i; break; } }
        if ($h === null) continue;
        $cols = [];
        $maxCol = max(array_keys($rows[$h] + ($rows[$h + 1] ?? [])) ?: [0]);
        for ($c = 0; $c <= $maxCol; $c++) $cols[$c] = strtolower(($rows[$h][$c] ?? '') . ' ' . ($rows[$h + 1][$c] ?? ''));
        $find = function (array $words) use ($cols) {
            foreach ($cols as $c => $t) { foreach ($words as $w) if (strpos($t, $w) !== false) return $c; }
            return null;
        };
        $ix = ['gstin' => $find(['gstin of supplier']), 'name' => $find(['trade/legal', 'legal name', 'trade name']),
               'no' => $find($type === 'CDNR' ? ['note number', 'note no'] : ['invoice number', 'invoice no']),
               'date' => $find($type === 'CDNR' ? ['note date'] : ['invoice date']), 'value' => $find($type === 'CDNR' ? ['note value'] : ['invoice value']),
               'taxable' => $find(['taxable value']), 'igst' => $find(['integrated']), 'cgst' => $find(['central']), 'sgst' => $find(['state/ut', 'state tax']),
               'cess' => $find(['cess']), 'period' => $find(['period']), 'filed' => $find(['filing date']), 'itc' => $find(['itc availability'])];
        if ($ix['gstin'] === null || $ix['no'] === null) continue;
        $g = fn($r, $k) => $ix[$k] === null ? '' : ($r[$ix[$k]] ?? '');
        foreach (array_slice($rows, $h + 1) as $r) {
            if (!gstValidGstin($g($r, 'gstin')) || trim($g($r, 'no')) === '') continue;
            $out['lines'][] = ['doc_type' => $type, 'supplier_gstin' => strtoupper($g($r, 'gstin')), 'supplier_name' => $g($r, 'name') ?: null,
                'doc_no' => $g($r, 'no'), 'doc_date' => gstDate($g($r, 'date')), 'doc_value' => gstNum($g($r, 'value')), 'taxable' => gstNum($g($r, 'taxable')),
                'igst' => gstNum($g($r, 'igst')), 'cgst' => gstNum($g($r, 'cgst')), 'sgst' => gstNum($g($r, 'sgst')), 'cess' => gstNum($g($r, 'cess')),
                'itc_available' => $g($r, 'itc') ?: null, 'supplier_period' => $g($r, 'period') ?: null, 'supplier_filed_on' => gstDate($g($r, 'filed'))];
        }
    }
    return $out;
}

/** Our companies (entities) by GSTIN. */
function gstEntities(PDO $pdo): array {
    $out = [];
    foreach ($pdo->query("SELECT id, name, gstin FROM entities")->fetchAll(PDO::FETCH_ASSOC) as $e) {
        if (gstValidGstin($e['gstin'])) $out[strtoupper(trim($e['gstin']))] = $e;
    }
    return $out;
}

/**
 * Import a GSTR-2B file. Uploading the same GSTIN + month again replaces that month's lines.
 * $override: ['return_period' => 'MMYYYY', 'our_gstin' => ...] when the file does not say it (Excel).
 */
function gstImport2B(PDO $pdo, string $path, string $fileName, array $override = [], ?int $userId = null): array {
    gstEnsureSchema($pdo);
    if (filesize($path) > 20 * 1024 * 1024) throw new Exception('The file is larger than 20 MB.');
    $p = gstParse2B($path, $fileName);
    $oG = strtoupper(trim($override['our_gstin'] ?? '')); $oP = trim($override['return_period'] ?? '');
    // The file's own GSTIN / month win; a different choice on the form is a mistake, not an override
    if ($oG && !empty($p['our_gstin']) && $oG !== $p['our_gstin']) throw new Exception("This file is for GSTIN {$p['our_gstin']}, not the company you chose ($oG).");
    if ($oP && !empty($p['return_period']) && $oP !== $p['return_period']) throw new Exception('This file is the GSTR-2B of ' . date('M Y', mktime(0, 0, 0, (int)substr($p['return_period'], 0, 2), 1, (int)substr($p['return_period'], 2))) . ', not the month you chose. Clear the month box or pick the right month.');
    $gstin = $oG ?: strtoupper($p['our_gstin'] ?? '');
    $period = $oP ?: ($p['return_period'] ?? '');
    $ents = gstEntities($pdo);
    if (!isset($ents[$gstin])) throw new Exception($gstin ? "GSTIN $gstin in this file is not one of our companies." : 'Could not read our GSTIN from the file. Choose the company.');
    if (!preg_match('/^(0[1-9]|1[0-2])20\d{2}$/', $period)) throw new Exception('Could not read the month of this GSTR-2B. Choose the month.');
    if (!$p['lines']) throw new Exception('No invoices found in this file (B2B section is empty).');
    $source = substr((string)file_get_contents($path, false, null, 0, 2), 0, 2) === 'PK' ? 'xlsx' : 'json';
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT id FROM gst_2b_imports WHERE our_gstin = ? AND return_period = ?");
        $st->execute([$gstin, $period]);
        if ($old = $st->fetchColumn()) {
            $pdo->prepare("DELETE FROM gst_2b_lines WHERE import_id = ?")->execute([$old]);
            $pdo->prepare("UPDATE gst_2b_imports SET source = ?, file_name = ?, line_count = ?, created_by = ?, created_at = NOW() WHERE id = ?")
                ->execute([$source, mb_substr($fileName, 0, 255), count($p['lines']), $userId, $old]);
            $importId = (int)$old;
        } else {
            $pdo->prepare("INSERT INTO gst_2b_imports (our_gstin, entity_id, return_period, source, file_name, line_count, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$gstin, $ents[$gstin]['id'], $period, $source, mb_substr($fileName, 0, 255), count($p['lines']), $userId]);
            $importId = (int)$pdo->lastInsertId();
        }
        $ins = $pdo->prepare("INSERT INTO gst_2b_lines (import_id, doc_type, supplier_gstin, supplier_name, doc_no, doc_no_norm, doc_date, doc_value, taxable, igst, cgst, sgst, cess, itc_available, supplier_period, supplier_filed_on)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($p['lines'] as $l) {
            $ins->execute([$importId, $l['doc_type'], $l['supplier_gstin'], $l['supplier_name'] ? mb_substr($l['supplier_name'], 0, 255) : null, mb_substr($l['doc_no'], 0, 50),
                mb_substr(gstNormNo($l['doc_no']), 0, 50), $l['doc_date'], $l['doc_value'], $l['taxable'], $l['igst'], $l['cgst'], $l['sgst'], $l['cess'],
                $l['itc_available'] ? mb_substr($l['itc_available'], 0, 10) : null, $l['supplier_period'] ? mb_substr($l['supplier_period'], 0, 10) : null, $l['supplier_filed_on']]);
        }
        $pdo->commit();
    } catch (Exception $e) { $pdo->rollBack(); throw $e; }
    if (function_exists('logActivity')) logActivity('gst_2b_import', 'gst_2b_imports', $importId, "GSTR-2B $period for $gstin imported: " . count($p['lines']) . ' documents');
    return ['import_id' => $importId, 'our_gstin' => $gstin, 'company' => $ents[$gstin]['name'], 'return_period' => $period, 'lines' => count($p['lines'])];
}

function gstImports(PDO $pdo): array {
    gstEnsureSchema($pdo);
    return $pdo->query("SELECT i.id, i.our_gstin, i.return_period, i.source, i.file_name, i.line_count, i.created_at, u.name AS uploaded_by, e.name AS company
                        FROM gst_2b_imports i LEFT JOIN users u ON u.id = i.created_by LEFT JOIN entities e ON e.id = i.entity_id
                        ORDER BY i.our_gstin, SUBSTRING(i.return_period, 3, 4) DESC, SUBSTRING(i.return_period, 1, 2) DESC")->fetchAll(PDO::FETCH_ASSOC);
}

function gstDeleteImport(PDO $pdo, int $id): void {
    gstEnsureSchema($pdo);
    $pdo->beginTransaction();
    $pdo->prepare("DELETE FROM gst_2b_lines WHERE import_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM gst_2b_imports WHERE id = ?")->execute([$id]);
    $pdo->commit();
    if (function_exists('logActivity')) logActivity('gst_2b_delete', 'gst_2b_imports', $id, 'GSTR-2B upload removed');
}

/**
 * Reconcile vendor bills dated $from..$to (vendor invoice date, else PO date) against every uploaded 2B.
 * $entityId: one of our companies (null = all). Returns ['bills' => [...], 'not_in_books' => [...], 'summary' => [...],
 * 'months' => uploaded months per GSTIN].
 */
function gstReconcile(PDO $pdo, ?string $from, ?string $to, ?int $entityId = null): array {
    gstEnsureSchema($pdo);
    $ents = gstEntities($pdo);
    $entGstin = [];
    foreach ($ents as $g => $e) $entGstin[(int)$e['id']] = $g;

    $w = "po.approval_status = 'approved' AND po.vendor_invoice_no IS NOT NULL AND po.vendor_invoice_no <> ''";
    $p = [];
    if ($from) { $w .= " AND COALESCE(po.vendor_invoice_date, po.po_date) >= ?"; $p[] = $from; }
    if ($to) { $w .= " AND COALESCE(po.vendor_invoice_date, po.po_date) <= ?"; $p[] = $to; }
    if ($entityId) { $w .= " AND po.entity_id = ?"; $p[] = $entityId; }
    $st = $pdo->prepare("SELECT po.id, po.po_number, po.entity_id, po.vendor_id, v.name AS vendor_name, v.gstin AS vendor_gstin, v.phone AS vendor_phone,
            po.vendor_invoice_no, COALESCE(po.vendor_invoice_date, po.po_date) AS bill_date, COALESCE(NULLIF(po.vendor_invoice_amount, 0), po.total_amount) AS bill_value,
            po.po_amount AS taxable, (po.cgst_amount + po.sgst_amount + po.igst_amount) AS gst
        FROM purchase_orders po LEFT JOIN partners v ON v.id = po.vendor_id WHERE $w ORDER BY bill_date DESC, po.id DESC");
    $st->execute($p);
    $bills = $st->fetchAll(PDO::FETCH_ASSOC);

    // All 2B B2B lines, by our GSTIN + supplier GSTIN
    $lines = [];
    foreach ($pdo->query("SELECT l.*, i.our_gstin, i.return_period FROM gst_2b_lines l JOIN gst_2b_imports i ON i.id = l.import_id WHERE l.doc_type = 'B2B'")->fetchAll(PDO::FETCH_ASSOC) as $l) {
        $lines[$l['our_gstin'] . '|' . $l['supplier_gstin']][] = $l;
    }
    // Uploaded 2B months per our GSTIN (YYYYMM), to tell "not filed" from "2B of that month not uploaded yet"
    $have = [];
    foreach ($pdo->query("SELECT our_gstin, CONCAT(SUBSTRING(return_period, 3, 4), SUBSTRING(return_period, 1, 2)) FROM gst_2b_imports")->fetchAll(PDO::FETCH_NUM) as [$g, $ym]) $have[$g][$ym] = true;
    $used = [];
    $sum = ['bills' => 0, 'matched' => 0, 'value_mismatch' => 0, 'probable' => 0, 'not_filed' => 0, 'no_gstin' => 0, 'no_gst' => 0, 'no_2b' => 0, 'gst_at_risk' => 0.0, 'gst_matched' => 0.0];
    foreach ($bills as &$b) {
        $b['bill_value'] = round((float)$b['bill_value'], 2);
        $b['gst'] = round((float)$b['gst'], 2);
        $vg = strtoupper(trim((string)$b['vendor_gstin']));
        $our = $entGstin[(int)$b['entity_id']] ?? null;
        $b['match'] = null;
        $sum['bills']++;
        if (!gstValidGstin($vg)) {
            if ($b['gst'] <= 0) { $b['status'] = 'no_gst'; $sum['no_gst']++; } else { $b['status'] = 'no_gstin'; $sum['no_gstin']++; }
            continue;
        }
        // Candidate lines: this vendor, billed to this company (or any company if the PO has none)
        $cands = [];
        foreach ($our ? [$our] : array_keys($ents) as $g) foreach ($lines["$g|$vg"] ?? [] as $l) $cands[] = $l;
        $norm = gstNormNo($b['vendor_invoice_no']);
        $tail = gstNumTail($b['vendor_invoice_no']);
        $found = null; $how = null;
        foreach ($cands as $l) { if (!isset($used[$l['id']]) && $l['doc_no_norm'] === $norm) { $found = $l; $how = 'number'; break; } }
        if (!$found && $tail !== '') foreach ($cands as $l) {
            if (!isset($used[$l['id']]) && gstNumTail($l['doc_no']) === $tail && abs((float)$l['doc_value'] - $b['bill_value']) <= 10) { $found = $l; $how = 'number_tail'; break; }
        }
        if (!$found) foreach ($cands as $l) {
            if (!isset($used[$l['id']]) && abs((float)$l['doc_value'] - $b['bill_value']) <= 1 && $l['doc_date'] && $b['bill_date']
                && abs(strtotime($l['doc_date']) - strtotime($b['bill_date'])) <= 7 * 86400) { $found = $l; $how = 'value_date'; break; }
        }
        if (!$found && $b['gst'] <= 0) { $b['status'] = 'no_gst'; $sum['no_gst']++; continue; }
        if (!$found) {
            $billYm = $b['bill_date'] ? date('Ym', strtotime($b['bill_date'])) : '';
            $uploaded = false;
            foreach ($our ? [$our] : array_keys($ents) as $g) if (isset($have[$g][$billYm])) $uploaded = true;
            if (!$uploaded) { $b['status'] = 'no_2b'; $sum['no_2b']++; continue; }
            $b['status'] = 'not_filed'; $sum['not_filed']++; $sum['gst_at_risk'] += $b['gst']; continue;
        }
        $used[$found['id']] = true;
        $diff = round((float)$found['doc_value'] - $b['bill_value'], 2);
        $b['match'] = ['line_id' => (int)$found['id'], 'doc_no' => $found['doc_no'], 'doc_date' => $found['doc_date'], 'doc_value' => (float)$found['doc_value'],
                       'gst' => round($found['igst'] + $found['cgst'] + $found['sgst'], 2), 'return_period' => $found['return_period'],
                       'supplier_filed_on' => $found['supplier_filed_on'], 'itc_available' => $found['itc_available'], 'how' => $how, 'value_diff' => $diff];
        if ($how !== 'number') { $b['status'] = 'probable'; $sum['probable']++; }
        elseif (abs($diff) > max(10, 0.005 * $b['bill_value'])) { $b['status'] = 'value_mismatch'; $sum['value_mismatch']++; }
        else { $b['status'] = 'matched'; $sum['matched']++; $sum['gst_matched'] += $b['match']['gst']; }
    }
    unset($b);

    // 2B documents (in the period) that match no bill in our books
    $nib = [];
    foreach ($lines as $group) foreach ($group as $l) {
        if (isset($used[$l['id']])) continue;
        if ($from && $l['doc_date'] && $l['doc_date'] < $from) continue;
        if ($to && $l['doc_date'] && $l['doc_date'] > $to) continue;
        if ($entityId && ($entGstin[$entityId] ?? '') !== $l['our_gstin']) continue;
        $nib[] = ['line_id' => (int)$l['id'], 'our_gstin' => $l['our_gstin'], 'supplier_gstin' => $l['supplier_gstin'], 'supplier_name' => $l['supplier_name'],
                  'doc_no' => $l['doc_no'], 'doc_date' => $l['doc_date'], 'doc_value' => (float)$l['doc_value'], 'gst' => round($l['igst'] + $l['cgst'] + $l['sgst'], 2),
                  'return_period' => $l['return_period'], 'itc_available' => $l['itc_available']];
    }
    usort($nib, fn($a, $b) => strcmp((string)$b['doc_date'], (string)$a['doc_date']));
    $sum['not_in_books'] = count($nib);
    $sum['gst_at_risk'] = round($sum['gst_at_risk'], 2);
    $sum['gst_matched'] = round($sum['gst_matched'], 2);
    $months = [];
    foreach (gstImports($pdo) as $i) $months[$i['our_gstin']][] = $i['return_period'];
    return ['bills' => $bills, 'not_in_books' => $nib, 'summary' => $sum, 'months' => $months];
}

/** Per-vendor roll-up of a reconciliation (for the vendor follow-up list). */
function gstVendorSummary(array $rec): array {
    $v = [];
    foreach ($rec['bills'] as $b) {
        $k = (int)$b['vendor_id'];
        $v[$k] = $v[$k] ?? ['vendor_id' => $k, 'vendor_name' => $b['vendor_name'], 'vendor_gstin' => $b['vendor_gstin'], 'vendor_phone' => $b['vendor_phone'], 'bills' => 0, 'matched' => 0, 'not_filed' => 0, 'issues' => 0, 'gst_at_risk' => 0.0];
        $v[$k]['bills']++;
        if ($b['status'] === 'matched') $v[$k]['matched']++;
        if ($b['status'] === 'not_filed') { $v[$k]['not_filed']++; $v[$k]['gst_at_risk'] += $b['gst']; }
        if (in_array($b['status'], ['value_mismatch', 'probable', 'no_gstin'], true)) $v[$k]['issues']++;
    }
    usort($v, fn($a, $b) => ($b['gst_at_risk'] <=> $a['gst_at_risk']) ?: ($b['not_filed'] <=> $a['not_filed']));
    return array_values($v);
}
